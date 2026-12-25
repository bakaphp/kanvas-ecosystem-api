<?php

declare(strict_types=1);

namespace Tests\Connectors\Dhl;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Dhl\Actions\CreateDhlShipmentAction;
use Kanvas\Connectors\Dhl\Actions\SyncDhlTrackingAction;
use Kanvas\Connectors\Dhl\Enums\CustomFieldEnum;
use Kanvas\Connectors\Dhl\Enums\DhlTrackingEventEnum;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Activities\NotifyDeliveryOrderStatusActivity;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Enums\ConfigurationEnum as ShippingConfigurationEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Traits\CreatesDhlOrder;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\TestCase;

#[Group('serial')]
final class DhlShippingDetailsTest extends TestCase
{
    use CreatesDhlOrder;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;
    private Regions $region;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->region = $this->createDefaultRegion($this->company, app(Apps::class), auth()->user());
        $this->configureDhl($this->company);
        $this->connectDhlIntegration($this->company, $this->region);
        $this->setUpDhlOrderStatuses();
        app(Apps::class)->set(ShippingConfigurationEnum::DEFAULT_BOX_CM->value, ['length' => 30, 'width' => 20, 'height' => 10]);
        $this->fakeShipmentDocuments();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        app(Apps::class)->del(ShippingConfigurationEnum::DEFAULT_BOX_CM->value);

        parent::tearDown();
    }

    #[DataProvider('trackingCodes')]
    public function testEveryDhlEventCodeMapsToTheCommonStatus(string $code, ShippingStatusEnum $expected): void
    {
        $this->assertSame($expected, DhlTrackingEventEnum::from($code)->shippingStatus());
    }

    public static function trackingCodes(): array
    {
        return [
            'picked up' => ['PU', ShippingStatusEnum::IN_TRANSIT],
            'processed' => ['PL', ShippingStatusEnum::IN_TRANSIT],
            'departed' => ['DF', ShippingStatusEnum::IN_TRANSIT],
            'arrived' => ['AR', ShippingStatusEnum::IN_TRANSIT],
            'with courier' => ['WC', ShippingStatusEnum::OUT_FOR_DELIVERY],
            'delivered' => ['OK', ShippingStatusEnum::DELIVERED],
            'returned' => ['RT', ShippingStatusEnum::RETURNED],
            'refused' => ['RD', ShippingStatusEnum::RETURNED],
            'not home' => ['NH', ShippingStatusEnum::EXCEPTION],
        ];
    }

    public function testBookingStoresTheTrackingAndTheChargeOnTheQuotedRow(): void
    {
        $response = $this->dhlShipmentResponse() + [
            'shipmentCharges' => [
                ['currencyType' => 'PULCL', 'priceCurrency' => 'USD', 'price' => 14.2],
                ['currencyType' => 'BILLC', 'priceCurrency' => 'DOP', 'price' => 812.4],
            ],
        ];
        $this->fakeDhl([self::DHL_HOST . '/shipments' => Http::response($response, 201)]);
        $order = $this->dhlOrder($this->company, 'ready-for-dispatch');
        $quoted = $this->quotedRow($order);

        new CreateDhlShipmentAction($order)->execute();

        $quoted->refresh();
        $this->assertCount(1, $order->shippingDetails()->get());
        $this->assertSame(ShippingStatusEnum::BOOKED, $quoted->status);
        $this->assertSame(self::DHL_AWB, $quoted->tracking_number);
        $this->assertSame('https://www.dhl.com/do-en/home/tracking.html?tracking-id=' . self::DHL_AWB, $quoted->tracking_url);
        $this->assertSame('812.40', $quoted->carrier_charge);
        $this->assertSame('842.50', $quoted->carrier_amount);
        $this->assertNotNull($quoted->booked_at);
    }

    public function testBookingIgnoresAChargeThatIsNotInTheBillingCurrency(): void
    {
        $response = $this->dhlShipmentResponse() + [
            'shipmentCharges' => [
                ['currencyType' => 'PULCL', 'priceCurrency' => 'USD', 'price' => 14.2],
            ],
        ];
        $this->fakeDhl([self::DHL_HOST . '/shipments' => Http::response($response, 201)]);
        $order = $this->dhlOrder($this->company, 'ready-for-dispatch');
        $quoted = $this->quotedRow($order);

        new CreateDhlShipmentAction($order)->execute();

        $this->assertNull($quoted->refresh()->carrier_charge);
        $this->assertSame(self::DHL_AWB, $quoted->tracking_number);
    }

    public function testBookingWithoutAChargeInTheResponseKeepsItEmptyAndStillDispatches(): void
    {
        $this->fakeDhl([self::DHL_HOST . '/shipments' => Http::response($this->dhlShipmentResponse(), 201)]);
        $order = $this->dhlOrder($this->company, 'ready-for-dispatch');
        $quoted = $this->quotedRow($order);

        new CreateDhlShipmentAction($order)->execute();

        $this->assertNull($quoted->refresh()->carrier_charge);
        $this->assertSame('dispatched', $this->statusSlugOf($order));
    }

    public function testThePollerWritesTheTimelineAndTheDeliveredStatus(): void
    {
        $order = $this->dispatchedOrder('1111111111');
        $quoted = $this->quotedRow($order);
        $this->fakeTracking('1111111111', [
            $this->dhlEvent(
                'PU',
                '2026-11-10',
                '09:00:00',
                'Shipment picked up',
            ),
            $this->dhlEvent(
                'WC',
                '2026-11-11',
                '08:00:00',
                'With delivery courier',
            ),
            $this->dhlEvent(
                'OK',
                '2026-11-11',
                '14:30:00',
                'Delivered',
            ),
        ]);

        $this->sync();

        $quoted->refresh();
        $this->assertSame(ShippingStatusEnum::DELIVERED, $quoted->status);
        $this->assertSame('2026-11-11 14:30:00', $quoted->delivered_at->toDateTimeString());
        $this->assertSame(['PU', 'WC', 'OK'], $quoted->events->pluck('raw_code')->all());
        $this->assertSame('Shipment picked up', $quoted->events->first()->description);
        $this->assertSame('Santo Domingo - Dominican Republic', $quoted->events->first()->location);
    }

    public function testPollingTheSameEventsAgainAddsNothing(): void
    {
        $order = $this->dispatchedOrder('2222222222');
        $quoted = $this->quotedRow($order);
        $this->fakeTracking('2222222222', [$this->dhlEvent('PU', '2026-11-10', '09:00:00')]);

        $this->sync();
        $this->sync();

        $this->assertCount(1, $quoted->events()->get());
    }

    public function testAnUnmappedDhlCodeKeepsTheRawCodeWithoutChangingTheStatus(): void
    {
        $order = $this->dispatchedOrder('3333333333');
        $quoted = $this->quotedRow($order);
        $this->fakeTracking('3333333333', [
            $this->dhlEvent('PU', '2026-11-10', '09:00:00'),
            $this->dhlEvent(
                'ZZ',
                '2026-11-10',
                '12:00:00',
                'Customs clearance event',
            ),
        ]);

        $this->sync();

        $quoted->refresh();
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $quoted->status);
        $this->assertSame('ZZ', $quoted->events->last()->raw_code);
        $this->assertSame(ShippingStatusEnum::IN_TRANSIT, $quoted->events->last()->status);
    }

    public function testAnOrderQuotedBeforeTheDetailsExistedGetsItsRowFromThePoller(): void
    {
        $order = $this->dispatchedOrder('4444444444');
        $order->set(NotifyDeliveryOrderStatusActivity::TRACKING_URL_FIELD, 'https://dhl.test/4444444444');
        $this->fakeTracking('4444444444', [$this->dhlEvent(
            'NH',
            '2026-11-11',
            '11:00:00',
            'Not home',
        )]);

        $this->sync();

        $detail = $order->shippingDetails()->firstOrFail();
        $this->assertSame('dhl:n', $detail->shipping_service);
        $this->assertSame('842.50', $detail->carrier_amount);
        $this->assertSame('4444444444', $detail->tracking_number);
        $this->assertSame('https://dhl.test/4444444444', $detail->tracking_url);
        $this->assertSame(ShippingStatusEnum::EXCEPTION, $detail->status);
    }

    public function testADeliveredOrderWhoseShipmentMissedTheLastEventIsRepairedFromTheStoredTracking(): void
    {
        $order = $this->dhlOrder($this->company, 'delivered', [
            'tracking_client_id' => '6666666666',
            'shipped_date' => now()->toDateTimeString(),
            'currency' => 'DOP',
        ]);
        $quoted = $this->quotedRow($order);
        $order->set(CustomFieldEnum::EPOD_STORED_AT->value, now()->toIso8601String());
        $order->set(CustomFieldEnum::TRACKING->value, [
            'shipmentTrackingNumber' => '6666666666',
            'events' => [$this->dhlEvent('OK', '2026-11-11', '14:30:00')],
        ]);
        Http::fake();

        $this->sync();

        $this->assertSame(ShippingStatusEnum::DELIVERED, $quoted->refresh()->status);
        Http::assertNothingSent();
    }

    public function testAnOrderWithoutAQuoteGetsADefaultRowFromThePoller(): void
    {
        $order = $this->dhlOrder($this->company, 'dispatched', [
            'tracking_client_id' => '5555555555',
            'shipped_date' => now()->toDateTimeString(),
            'currency' => 'DOP',
            'metadata' => [],
        ]);
        $this->fakeTracking('5555555555', [$this->dhlEvent(
            'NH',
            '2026-11-11',
            '11:00:00',
            'Not home',
        )]);

        $this->sync();

        $detail = $order->shippingDetails()->firstOrFail();
        $this->assertSame('dhl:default', $detail->shipping_service);
        $this->assertSame('0.00', $detail->carrier_amount);
    }

    private function quotedRow(Order $order): OrderShippingDetail
    {
        return OrderShippingDetail::query()->create([
            'apps_id' => $order->apps_id,
            'companies_id' => $order->companies_id,
            'orders_id' => $order->getId(),
            'shipping_service' => 'dhl:n',
            'customer_amount' => 842.5,
            'carrier_amount' => 842.5,
            'currency' => 'DOP',
        ]);
    }

    private function sync(): array
    {
        return new SyncDhlTrackingAction(app(Apps::class), $this->company)->execute();
    }

    private function dispatchedOrder(string $awb): Order
    {
        return $this->dhlOrder($this->company, 'dispatched', [
            'tracking_client_id' => $awb,
            'shipped_date' => now()->toDateTimeString(),
            'currency' => 'DOP',
        ]);
    }

    private function fakeTracking(string $awb, array $events): void
    {
        Http::fake([
            self::DHL_HOST . '/tracking*' => Http::response($this->dhlTrackingResponse($awb, $events)),
            self::DHL_HOST . '/shipments/*/proof-of-delivery*' => Http::response($this->dhlEpodResponse()),
        ]);
    }
}
