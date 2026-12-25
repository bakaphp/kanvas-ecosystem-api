<?php

declare(strict_types=1);

namespace Tests\Connectors\Domex;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Domex\Actions\SyncDomexTrackingAction;
use Kanvas\Connectors\Domex\Enums\CustomFieldEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Enums\BookingStateEnum;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Tracking\Actions\FindTrackableOrdersAction;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Traits\HasDomexConfiguration;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\TestCase;

#[Group('serial')]
final class SyncDomexTrackingTest extends TestCase
{
    use CreatesDeliveryOrder;
    use DatabaseTransactions;
    use HasDomexConfiguration;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Notification::fake();
        $this->company = Companies::factory()->create();
        $this->configureDomex($this->company);
        $this->setUpDeliveryOrderStatuses();
    }

    public function testADeliveredPackageMovesTheOrderFulfillsItAndKeepsTheTimeline(): void
    {
        $order = $this->dispatchedOrder('WR000000000001');
        $this->fakeStatus(['WR000000000001' => [
            $this->row('ORD', 'Orden Recibida', '2026-12-25T11:49:51'),
            $this->row('CDR', 'Recolecta Realizada', '2026-12-26T09:00:00'),
            $this->row('CDE', 'Entregado', '2026-12-27T14:30:00'),
        ]]);

        $summary = $this->sync();

        $this->assertSame(['polled' => 1, 'transitioned' => 1], $summary);
        $this->assertSame('delivered', $this->statusSlugOf($order));
        $this->assertTrue($order->isFulfilled());
        $this->assertSame('CDE', $order->get(CustomFieldEnum::TRACKING->value)[2]['EstatusID']);
        $detail = $this->detailOf($order);
        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertSame(['ORD', 'CDR', 'CDE'], $detail->events()->reorder()->orderBy('occurred_at')->pluck('raw_code')->all());
    }

    public function testTheLocalDateIsReadWithItsZoneOffset(): void
    {
        $order = $this->dispatchedOrder('WR000000000002');
        $this->fakeStatus(['WR000000000002' => [$this->row('ORD', 'Orden Recibida', '2026-12-25T11:49:51')]]);

        $this->sync();

        $event = $this->detailOf($order)->events()->first();
        $this->assertSame('2026-12-25 15:49:51', Carbon::parse($event->occurred_at)->utc()->toDateTimeString());
        $this->assertSame('Santo Domingo', $event->location);
    }

    public function testAPackageReturnedToTheSenderMovesTheOrderToReturned(): void
    {
        $order = $this->dispatchedOrder('WR000000000003');
        $this->fakeStatus(['WR000000000003' => [$this->row('ORT', 'Orden Retornada', '2026-12-28T10:00:00')]]);

        $this->sync();

        $this->assertSame('returned', $this->statusSlugOf($order));
        $this->assertSame(ShippingStatusEnum::RETURNED, $this->detailOf($order)->status);
    }

    public function testAFailedAttemptAndAnUnknownCodeKeepTheOrderDispatched(): void
    {
        $failed = $this->dispatchedOrder('WR000000000004');
        $unknown = $this->dispatchedOrder('WR000000000005');
        $this->fakeStatus([
            'WR000000000004' => [$this->row("\tEIF", 'Intento Fallido', '2026-12-27T11:00:00')],
            'WR000000000005' => [$this->row('XYZ', 'Algo nuevo', '2026-12-27T11:00:00')],
        ]);

        $summary = $this->sync();

        $this->assertSame(['polled' => 2, 'transitioned' => 0], $summary);
        $this->assertSame('dispatched', $this->statusSlugOf($failed));
        $this->assertSame('dispatched', $this->statusSlugOf($unknown));
        $this->assertSame(ShippingStatusEnum::EXCEPTION, $this->detailOf($failed)->status);
        $this->assertSame('EIF', $this->detailOf($failed)->events()->first()->raw_code);
        $this->assertSame('XYZ', $this->detailOf($unknown)->events()->first()->raw_code);
        $this->assertNotSame(ShippingStatusEnum::EXCEPTION, $this->detailOf($unknown)->status);
    }

    public function testARepeatedPollDoesNotDuplicateEvents(): void
    {
        $order = $this->dispatchedOrder('WR000000000006');
        $this->fakeStatus(['WR000000000006' => [$this->row('CDR', 'Recolecta Realizada', '2026-12-26T09:00:00')]]);

        $this->sync();
        $this->sync();

        $this->assertSame(1, $this->detailOf($order)->events()->count());
    }

    public function testOneFailingPackageDoesNotStopTheOthers(): void
    {
        $this->dispatchedOrder('WR000000000007');
        $delivered = $this->dispatchedOrder('WR000000000008');
        Http::fake([
            self::DOMEX_TOKEN_URL => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            self::DOMEX_API_HOST . '/Courier/PaquetesEstatus?PaqueteID=WR000000000007*' => Http::response('', 500),
            self::DOMEX_API_HOST . '/Courier/PaquetesEstatus?PaqueteID=WR000000000008*' => Http::response([
                $this->row('CDE', 'Entregado', '2026-12-27T14:30:00'),
            ]),
        ]);

        $summary = $this->sync();

        $this->assertSame(['polled' => 1, 'transitioned' => 1], $summary);
        $this->assertSame('delivered', $this->statusSlugOf($delivered));
    }

    public function testOtherCarriersManualReviewAndStaleOrdersAreNotPolled(): void
    {
        Http::fake([self::DOMEX_TOKEN_URL => Http::response(['access_token' => 'tok', 'expires_in' => 3600])]);
        $this->deliveryOrder($this->company, 'dispatched', [
            'metadata' => ['shipping' => ['provider' => 'dhl']],
            'tracking_client_id' => '1111111111',
            'shipped_date' => Carbon::now()->toDateTimeString(),
        ]);
        $review = $this->dispatchedOrder('WR000000000009');
        $review->set(CustomFieldEnum::BOOKING_STATE->value, BookingStateEnum::MANUAL_REVIEW->value);
        $this->dispatchedOrder('WR000000000010', Carbon::now()->subDays(FindTrackableOrdersAction::STALE_AFTER_DAYS + 1));

        $summary = $this->sync();

        $this->assertSame(['polled' => 0, 'transitioned' => 0], $summary);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'PaquetesEstatus'));
    }

    private function sync(): array
    {
        return new SyncDomexTrackingAction(app(Apps::class), $this->company)->execute();
    }

    private function dispatchedOrder(string $guide, ?Carbon $shippedAt = null): Order
    {
        return $this->deliveryOrder($this->company, 'dispatched', [
            'metadata' => ['shipping' => ['provider' => 'domex', 'service' => 'nacional']],
            'tracking_client_id' => $guide,
            'shipped_date' => ($shippedAt ?? Carbon::now())->toDateTimeString(),
        ]);
    }

    private function detailOf(Order $order): OrderShippingDetail
    {
        return OrderShippingDetail::query()->where('orders_id', $order->getId())->firstOrFail();
    }

    private function fakeStatus(array $rowsByGuide): void
    {
        $fakes = [self::DOMEX_TOKEN_URL => Http::response(['access_token' => 'tok', 'expires_in' => 3600])];

        foreach ($rowsByGuide as $guide => $rows) {
            $fakes[self::DOMEX_API_HOST . '/Courier/PaquetesEstatus?PaqueteID=' . $guide . '*'] = Http::response($rows);
        }

        Http::fake($fakes);
    }

    private function row(string $code, string $name, string $localDate): array
    {
        return [
            'PaqueteID' => 'WR0000000000000001',
            'LocalidadID' => 'DO.MLL',
            'ProvinciaID' => '1',
            'ProvinciaNombre' => 'Distrito Nacional',
            'CiudadID' => '2140100101',
            'CiudadNombre' => 'Santo Domingo',
            'EstatusID' => $code,
            'EstatusNombre' => $name,
            'Fecha' => $localDate,
            'ZonaHoraria' => '-04:00',
        ];
    }
}
