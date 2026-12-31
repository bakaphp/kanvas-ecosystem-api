<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Orders\Enums\DateGroupByEnum;
use Kanvas\Souk\Shipping\Details\Actions\CloseOrderShipmentsAction;
use Kanvas\Souk\Shipping\Details\Actions\GetCarrierPayablesAction;
use Kanvas\Souk\Shipping\Details\Actions\GetPendingCarrierShipmentsAction;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingEventAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\TestCase;

final class CarrierPayablesTest extends TestCase
{
    use CreatesDeliveryOrder;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;
    private int $lastOrderId = 900000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->setUpDeliveryOrderStatuses();
    }

    #[DataProvider('pricingCases')]
    public function testTheCarrierIsOwedTheSameWhateverTheShopperPaid(float $customerAmount, float $margin): void
    {
        $this->shipment(['customer_amount' => $customerAmount, 'carrier_charge' => 32.93]);

        $row = $this->payables()[0];

        $this->assertSame($customerAmount, $row['customer_total']);
        $this->assertSame(32.93, $row['payable_total']);
        $this->assertSame(0.0, $row['billing_difference']);
        $this->assertSame($margin, $row['margin']);
    }

    public static function pricingCases(): array
    {
        return [
            'loss' => [5.0, -27.93],
            'even' => [32.93, 0.0],
            'profit' => [39.52, 6.59],
            'free shipping' => [0.0, -32.93],
        ];
    }

    public function testAnEvenShipmentLosesMoneyWhenTheCarrierBillsMoreThanItQuoted(): void
    {
        $this->shipment(['customer_amount' => 32.93, 'carrier_charge' => 35.0]);

        $row = $this->payables()[0];

        $this->assertSame(35.0, $row['payable_total']);
        $this->assertSame(2.07, $row['billing_difference']);
        $this->assertSame(-2.07, $row['margin']);
    }

    public function testTheQuotedPriceIsOwedUntilTheCarrierBills(): void
    {
        $this->shipment(['carrier_charge' => 35.0]);
        $this->shipment(['carrier_charge' => null]);
        $this->shipment(['carrier_charge' => null, 'carrier_amount' => null]);

        $row = $this->payables()[0];

        $this->assertSame(3, $row['shipments']);
        $this->assertSame(1, $row['billed_shipments']);
        $this->assertSame(1, $row['unknown_cost_shipments']);
        $this->assertSame(35.0, $row['billed_total']);
        $this->assertSame(67.93, $row['payable_total']);
        $this->assertSame(2.07, $row['billing_difference']);
    }

    public function testShipmentsAreGroupedByTheirShippingDateCarrierAndCurrency(): void
    {
        $this->shipment(['created_at' => '2026-01-31 10:00:00', 'booked_at' => '2026-02-02 09:00:00']);
        $this->shipment(['booked_at' => '2026-02-08 23:00:00']);
        $this->shipment(['booked_at' => '2026-02-09 08:00:00', 'currency' => 'DOP']);
        $this->shipment([
            'shipping_service' => 'fake-b:ems',
            'booked_at' => null,
            'delivered_at' => '2026-02-10 08:00:00',
            'status' => 'delivered',
        ]);
        $this->shipment(['companies_id' => Companies::factory()->create()->getId()]);

        $this->assertSame(
            [['2026-02-01', 'fake-a', 'DOP', 1], ['2026-02-01', 'fake-a', 'USD', 2], ['2026-02-01', 'fake-b', 'USD', 1]],
            $this->summary(DateGroupByEnum::MONTH)
        );
        $this->assertSame(
            [['2026-02-09', 'fake-a', 'DOP', 1], ['2026-02-09', 'fake-b', 'USD', 1], ['2026-02-02', 'fake-a', 'USD', 2]],
            $this->summary(DateGroupByEnum::WEEK)
        );
    }

    public function testTheRangeIncludesBothDays(): void
    {
        $this->shipment(['booked_at' => '2026-02-01 00:00:00']);
        $this->shipment(['booked_at' => '2026-02-28 23:59:59']);
        $this->shipment(['booked_at' => '2026-03-01 00:00:00']);

        $rows = new GetCarrierPayablesAction(
            app: app(Apps::class),
            company: $this->company,
            from: Carbon::parse('2026-02-01'),
            to: Carbon::parse('2026-02-28'),
        )->execute();

        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]['shipments']);
    }

    public function testShipmentsThatHaveNotLeftArePendingAndNotOwed(): void
    {
        $this->shipment(['booked_at' => null, 'status' => 'pending']);

        $this->assertSame([], $this->payables());
        $this->assertSame(
            [['carrier' => 'fake-a', 'currency' => 'USD', 'shipments' => 1, 'quoted_total' => 32.93]],
            $this->pending()
        );
    }

    public function testACancelledOrderIsOwedOnlyWhenTheCarrierBilledIt(): void
    {
        $order = $this->deliveryOrder($this->company, 'cancelled', ['currency' => 'USD']);
        $detail = $this->shipment(['orders_id' => $order->getId()]);
        $this->shipment(['orders_id' => $order->getId(), 'booked_at' => null, 'status' => 'pending']);

        $this->assertSame([], $this->payables());
        $this->assertSame([], $this->pending());

        $detail->carrier_charge = 30.0;
        $detail->save();

        $this->assertSame(30.0, $this->payables()[0]['payable_total']);
    }

    public function testAQuoteReplacedByAnotherCarrierIsNeverOwed(): void
    {
        $order = $this->deliveryOrder($this->company, 'verifying', ['currency' => 'USD']);
        $this->shipment(['orders_id' => $order->getId(), 'booked_at' => null, 'status' => 'pending']);
        $used = $this->shipment([
            'orders_id' => $order->getId(),
            'shipping_service' => 'fake-b:default',
            'customer_amount' => 0,
            'carrier_amount' => 0,
            'booked_at' => null,
            'status' => 'pending',
        ]);
        new RecordShippingEventAction(
            detail: $used,
            status: ShippingStatusEnum::IN_TRANSIT,
            rawCode: 'picked-up',
            description: null,
            location: null,
            occurredAt: Carbon::parse('2026-02-02 10:00:00'),
        )->execute();

        $this->assertSame([], $this->pending());
        $this->assertOnlyTheUsedCarrierIsReported();

        new CloseOrderShipmentsAction(
            $order,
            ShippingStatusEnum::DELIVERED,
            Carbon::parse('2026-02-03 10:00:00')
        )->execute();

        $this->assertOnlyTheUsedCarrierIsReported();
    }

    public function testAShipmentMovedByHandIsOwedWhenTheOrderIsDelivered(): void
    {
        $order = $this->deliveryOrder($this->company, 'verifying', ['currency' => 'USD']);
        $this->shipment(['orders_id' => $order->getId(), 'booked_at' => null, 'status' => 'pending']);

        new CloseOrderShipmentsAction(
            $order,
            ShippingStatusEnum::DELIVERED,
            Carbon::parse('2026-02-03 10:00:00')
        )->execute();

        $this->assertSame(32.93, $this->payables()[0]['payable_total']);
    }

    private function assertOnlyTheUsedCarrierIsReported(): void
    {
        $rows = $this->payables();

        $this->assertCount(1, $rows);
        $this->assertSame('fake-b', $rows[0]['carrier']);
        $this->assertSame(0.0, $rows[0]['payable_total']);
        $this->assertSame(32.93, $rows[0]['customer_total']);
        $this->assertSame(32.93, $rows[0]['margin']);
    }

    private function payables(DateGroupByEnum $groupBy = DateGroupByEnum::MONTH): array
    {
        return new GetCarrierPayablesAction(app(Apps::class), $this->company, $groupBy)->execute();
    }

    private function pending(): array
    {
        return new GetPendingCarrierShipmentsAction(app(Apps::class), $this->company)->execute();
    }

    private function summary(DateGroupByEnum $groupBy): array
    {
        return array_map(
            fn (array $row): array => [$row['period_start'], $row['carrier'], $row['currency'], $row['shipments']],
            $this->payables($groupBy)
        );
    }

    private function shipment(array $overrides = []): OrderShippingDetail
    {
        return OrderShippingDetail::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'orders_id' => ++$this->lastOrderId,
            'shipping_service' => 'fake-a:std',
            'customer_amount' => 32.93,
            'carrier_amount' => 32.93,
            'currency' => 'USD',
            'status' => 'booked',
            'booked_at' => '2026-02-02 09:00:00',
            ...$overrides,
        ]);
    }
}
