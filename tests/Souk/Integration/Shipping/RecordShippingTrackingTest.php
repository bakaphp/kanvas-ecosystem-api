<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\CloseOrderShipmentsAction;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingBookingAction;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingEventAction;
use Kanvas\Souk\Shipping\Details\Actions\ResolveOrderShippingDetailAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\TestCase;

final class RecordShippingTrackingTest extends TestCase
{
    use CreatesDeliveryOrder;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->setUpDeliveryOrderStatuses();
    }

    public function testABookingStoresTheTrackingTheChargeAndMovesPendingToBooked(): void
    {
        $detail = $this->detail();

        new RecordShippingBookingAction(
            detail: $detail,
            trackingNumber: '1234567890',
            trackingUrl: 'https://carrier.test/track/1234567890',
            carrierCharge: 812.4,
            bookedAt: Carbon::parse('2026-12-01 09:00:00'),
        )->execute();

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::BOOKED, $detail->status);
        $this->assertSame('1234567890', $detail->tracking_number);
        $this->assertSame('https://carrier.test/track/1234567890', $detail->tracking_url);
        $this->assertSame('812.40', $detail->carrier_charge);
        $this->assertSame('2026-12-01 09:00:00', $detail->booked_at->toDateTimeString());
        $this->assertSame(['booking'], $detail->events->pluck('raw_code')->all());
        $this->assertSame([ShippingStatusEnum::BOOKED], $detail->events->pluck('status')->all());
    }

    public function testBookingAgainDoesNotPullTheStatusBackNorDuplicateTheEvent(): void
    {
        $detail = $this->detail();
        $this->book($detail);
        $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            'PU',
            '2026-12-02 10:00:00',
        );

        $this->book($detail->refresh());

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertCount(2, $detail->events);
    }

    public function testABookingWithACopyLoadedBeforeTheFirstScanKeepsTheNewerStatus(): void
    {
        $detail = $this->detail();
        $stale = OrderShippingDetail::query()->findOrFail($detail->getId());
        $this->book($detail);
        $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            'PU',
            '2026-12-02 10:00:00',
        );

        $this->book($stale);

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertSame(['booking', 'PU'], $detail->events->pluck('raw_code')->all());
    }

    public function testAMappedEventMovesTheStatusAndKeepsTheRawCodeAndLocation(): void
    {
        $detail = $this->detail();
        $this->book($detail);

        new RecordShippingEventAction(
            detail: $detail,
            status: ShippingStatusEnum::OUT_FOR_DELIVERY,
            rawCode: 'WC',
            description: 'With delivery courier',
            location: 'Santo Domingo',
            occurredAt: Carbon::parse('2026-12-03 08:00:00'),
        )->execute();

        $detail->refresh();
        $event = $detail->events->last();
        $this->assertSame(ShippingStatusEnum::OUT_FOR_DELIVERY, $detail->status);
        $this->assertSame('WC', $event->raw_code);
        $this->assertSame('With delivery courier', $event->description);
        $this->assertSame('Santo Domingo', $event->location);
        $this->assertSame(ShippingStatusEnum::OUT_FOR_DELIVERY, $event->status);
    }

    public function testADeliveredEventStampsTheDeliveryDate(): void
    {
        $detail = $this->detail();
        $this->book($detail);

        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            'OK',
            '2026-12-04 15:30:00',
        );

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertSame('2026-12-04 15:30:00', $detail->delivered_at->toDateTimeString());
    }

    public function testAnUnmappedCodeKeepsTheRawCodeWithoutChangingTheStatus(): void
    {
        $detail = $this->detail();
        $this->book($detail);
        $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            'PU',
            '2026-12-02 10:00:00',
        );

        $this->event(
            $detail,
            null,
            'XX',
            '2026-12-02 12:00:00',
            'Some new scan',
        );

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->status);
        $this->assertSame('XX', $detail->events->last()->raw_code);
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $detail->events->last()->status);
    }

    public function testTheSameEventPolledTwiceIsStoredOnce(): void
    {
        $detail = $this->detail();

        $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            'PU',
            '2026-12-02 10:00:00',
        );
        $second = $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            'PU',
            '2026-12-02 10:00:00',
        );

        $this->assertNull($second);
        $this->assertCount(1, $detail->events()->get());
    }

    public function testAnEventOlderThanTheTimelineIsKeptButDoesNotMoveTheStatusBack(): void
    {
        $detail = $this->detail();
        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            'OK',
            '2026-12-04 15:30:00',
        );

        $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            'PU',
            '2026-12-02 10:00:00',
        );

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertSame(['PU', 'OK'], $detail->events->pluck('raw_code')->all());
        $this->assertSame(
            [ShippingStatusEnum::IN_TRANSIT, ShippingStatusEnum::DELIVERED],
            $detail->events->pluck('status')->all()
        );
    }

    public function testAnUnmappedScanDoesNotBlockAnEarlierMappedEvent(): void
    {
        $detail = $this->detail();
        $this->book($detail);
        $this->event(
            $detail,
            null,
            'XX',
            '2026-12-05 10:00:00',
        );

        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            'OK',
            '2026-12-04 15:30:00',
        );

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertSame('2026-12-04 15:30:00', $detail->delivered_at->toDateTimeString());
    }

    public function testALateCallbackDoesNotReopenADeliveredShipment(): void
    {
        $detail = $this->detail();
        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            '2',
            '2026-12-04 15:30:00',
        );

        $this->event(
            $detail,
            ShippingStatusEnum::IN_TRANSIT,
            '1',
            '2026-12-04 15:31:00',
        );

        $detail->refresh();
        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertCount(2, $detail->events);
    }

    public function testADeliveredShipmentCanStillBeReturned(): void
    {
        $detail = $this->detail();
        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            'OK',
            '2026-12-04 15:30:00',
        );

        $this->event(
            $detail,
            ShippingStatusEnum::RETURNED,
            'RT',
            '2026-12-06 09:00:00',
        );

        $this->assertSame(ShippingStatusEnum::RETURNED, $detail->refresh()->status);
    }

    public function testResolvingReusesTheRowOfTheSameProviderAndCreatesOneWhenTheOrderHasNone(): void
    {
        $order = $this->orderCharging(55.0);

        $created = new ResolveOrderShippingDetailAction($order, 'tookan', 'delivery')->execute();
        $again = new ResolveOrderShippingDetailAction($order, 'tookan', 'delivery')->execute();
        $other = new ResolveOrderShippingDetailAction($order, 'dhl')->execute();

        $this->assertSame($created->getId(), $again->getId());
        $this->assertNotSame($created->getId(), $other->getId());
        $this->assertSame('tookan:delivery', $created->shipping_service);
        $this->assertSame('55.00', $created->customer_amount);
        $this->assertSame('DOP', $created->currency);
        $this->assertSame(ShippingStatusEnum::PENDING, $created->refresh()->status);
    }

    public function testASecondCarrierDoesNotCountTheShopperPriceAgain(): void
    {
        $order = $this->deliveryOrder($this->company, 'verifying', [
            'shipping_price_gross_amount' => 100.0,
            'currency' => 'DOP',
            'metadata' => ['shipping' => [
                'provider' => 'fake-a',
                'service' => 'std',
                'quoted_amount' => 80.0,
                'currency' => 'DOP',
                'quoted_at' => '2026-12-01T10:00:00+00:00',
            ]],
        ]);

        $delivery = new ResolveOrderShippingDetailAction($order, 'tookan', 'delivery')->execute();

        $quoted = $order->shippingDetails()->where('shipping_service', 'fake-a:std')->firstOrFail();
        $this->assertSame('100.00', $quoted->customer_amount);
        $this->assertSame('80.00', $quoted->carrier_amount);
        $this->assertSame('tookan:delivery', $delivery->shipping_service);
        $this->assertSame('0.00', $delivery->customer_amount);
        $this->assertSame('0.00', $delivery->carrier_amount);
    }

    public function testAnOrderMarkedDeliveredByHandClosesItsShipment(): void
    {
        $order = $this->deliveryOrder($this->company, 'dispatched', ['currency' => 'DOP']);
        $detail = new ResolveOrderShippingDetailAction($order, 'fake-a', 'std')->execute();

        $order->transitionToStatus($this->company->user, 'delivered');

        $detail->refresh();
        $this->assertSame('delivered', $this->statusSlugOf($order));
        $this->assertSame(ShippingStatusEnum::DELIVERED, $detail->status);
        $this->assertNotNull($detail->delivered_at);
        $this->assertSame(['order'], $detail->events->pluck('raw_code')->all());
    }

    public function testTheCarrierScanCorrectsTheDateOfAShipmentClosedByHand(): void
    {
        $detail = $this->detail();
        $this->close($detail, ShippingStatusEnum::DELIVERED, '2026-12-05 18:00:00');

        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            'OK',
            '2026-12-05 14:30:00',
        );

        $detail->refresh();
        $this->assertSame('2026-12-05 14:30:00', $detail->delivered_at->toDateTimeString());
        $this->assertTrue($detail->wasClosedByCarrier());
    }

    public function testClosingAShipmentTheCarrierAlreadyDeliveredAddsNothing(): void
    {
        $detail = $this->detail();
        $this->event(
            $detail,
            ShippingStatusEnum::DELIVERED,
            'OK',
            '2026-12-05 14:30:00',
        );

        $this->close($detail, ShippingStatusEnum::DELIVERED, '2026-12-05 18:00:00');

        $detail->refresh();
        $this->assertSame('2026-12-05 14:30:00', $detail->delivered_at->toDateTimeString());
        $this->assertSame(['OK'], $detail->events->pluck('raw_code')->all());
    }

    private function close(OrderShippingDetail $detail, ShippingStatusEnum $status, string $closedAt): void
    {
        new CloseOrderShipmentsAction($detail->order, $status, Carbon::parse($closedAt))->execute();
    }

    private function detail(): OrderShippingDetail
    {
        $order = $this->orderCharging(100.0);

        return new ResolveOrderShippingDetailAction($order, 'fake-a', 'std')->execute();
    }

    private function orderCharging(float $shippingPrice): Order
    {
        return $this->deliveryOrder(
            $this->company,
            'verifying',
            ['shipping_price_gross_amount' => $shippingPrice, 'currency' => 'DOP']
        );
    }

    private function book(OrderShippingDetail $detail): void
    {
        new RecordShippingBookingAction(
            detail: $detail,
            trackingNumber: 'AWB1',
            trackingUrl: null,
            bookedAt: Carbon::parse('2026-12-01 09:00:00'),
        )->execute();
    }

    private function event(
        OrderShippingDetail $detail,
        ?ShippingStatusEnum $status,
        string $rawCode,
        string $occurredAt,
        ?string $description = null,
    ): mixed {
        return new RecordShippingEventAction(
            detail: $detail,
            status: $status,
            rawCode: $rawCode,
            description: $description,
            location: null,
            occurredAt: Carbon::parse($occurredAt),
        )->execute();
    }
}
