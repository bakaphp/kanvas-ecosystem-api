<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\BackfillOrderShippingDetailsAction;
use Kanvas\Souk\Shipping\Details\Actions\GetShippingMarginReportAction;
use Kanvas\Souk\Shipping\Details\Actions\RecordOrderShippingDetailsAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Souk\Concerns\CreatesDeliveryOrder;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\Souk\Concerns\CreatesShippingTiers;
use Tests\TestCase;

final class OrderShippingDetailsTest extends TestCase
{
    use CreatesDeliveryOrder;
    use CreatesFreeShippingRules;
    use CreatesShippingTiers;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'commerce', 'inventory', 'crm', 'ecosystem'];

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Companies::factory()->create();
        $this->setUpDeliveryOrderStatuses();
    }

    public function testAPaidTierOrderKeepsWhatTheShopperPaidAndWhatTheCarrierCharges(): void
    {
        $tier = $this->createShippingTier($this->company);
        $order = $this->orderWithShipping(110.0, $this->tierShipping(carrierAmount: 100.0));

        $detail = $this->record($order, $this->tierShipping(carrierAmount: 100.0), 110.0);

        $this->assertSame($tier->getId(), $detail->shipping_tiers_id);
        $this->assertSame('fake-a:std', $detail->shipping_service);
        $this->assertSame('fake-a', $detail->carrier);
        $this->assertSame('110.00', $detail->customer_amount);
        $this->assertSame('100.00', $detail->carrier_amount);
        $this->assertSame(10.0, $detail->margin());
        $this->assertSame('DOP', $detail->currency);
        $this->assertSame(ShippingStatusEnum::PENDING, $detail->status);
        $this->assertNull($detail->free_shipping_reason);
        $this->assertSame($this->company->getId(), (int) $detail->companies_id);
        $this->assertSame(app(Apps::class)->getId(), (int) $detail->apps_id);
    }

    public function testAFreeTierOrderChargesNothingAndKeepsTheCarrierAmountAndTheRule(): void
    {
        $this->createShippingTier($this->company);
        $rule = $this->createFreeShippingRule($this->company, ['services' => ['tier:standard']]);
        $shipping = $this->tierShipping(carrierAmount: 100.0) + [
            'free_shipping_reason' => 'threshold',
            'free_shipping_rule_id' => $rule->getId(),
            'free_shipping_rule_name' => $rule->name,
        ];
        $order = $this->orderWithShipping(0.0, $shipping);

        $detail = $this->record($order, $shipping, 0.0);

        $this->assertSame('0.00', $detail->customer_amount);
        $this->assertSame('100.00', $detail->carrier_amount);
        $this->assertSame(-100.0, $detail->margin());
        $this->assertSame('threshold', $detail->free_shipping_reason);
        $this->assertSame($rule->getId(), $detail->free_shipping_rules_id);
        $this->assertSame($rule->getId(), $detail->freeShippingRule->getId());
    }

    public function testAProratedFreeShippingOrderKeepsTheShareTheShopperPays(): void
    {
        $shipping = $this->plainShipping() + [
            'free_shipping_reason' => 'threshold',
            'carrier_amount' => 100.0,
            'free_shipping_rule_id' => null,
        ];
        $order = $this->orderWithShipping(40.0, $shipping);

        $detail = $this->record($order, $shipping, 40.0);

        $this->assertSame('40.00', $detail->customer_amount);
        $this->assertSame('100.00', $detail->carrier_amount);
        $this->assertNull($detail->free_shipping_rules_id);
    }

    public function testACouponThatFreedShippingKeepsTheReasonWithoutARule(): void
    {
        $shipping = $this->plainShipping() + [
            'free_shipping_reason' => 'coupon',
            'carrier_amount' => 100.0,
            'free_shipping_rule_id' => null,
            'free_shipping_coupon_code' => 'FREESHIP',
        ];
        $order = $this->orderWithShipping(0.0, $shipping);

        $detail = $this->record($order, $shipping, 0.0);

        $this->assertSame('coupon', $detail->free_shipping_reason);
        $this->assertNull($detail->free_shipping_rules_id);
    }

    public function testACartWithoutTiersUsesTheQuotedAmountAsTheCarrierAmount(): void
    {
        $order = $this->orderWithShipping(100.0, $this->plainShipping());

        $detail = $this->record($order, $this->plainShipping(), 100.0);

        $this->assertNull($detail->shipping_tiers_id);
        $this->assertSame('100.00', $detail->carrier_amount);
        $this->assertSame('100.00', $detail->customer_amount);
        $this->assertSame(0.0, $detail->margin());
    }

    public function testRecordingTheSameShipmentTwiceKeepsOneRow(): void
    {
        $order = $this->orderWithShipping(100.0, $this->plainShipping());

        $this->record($order, $this->plainShipping(), 100.0);
        $this->record($order, $this->plainShipping(), 100.0);

        $this->assertCount(1, $order->shippingDetails()->get());
    }

    public function testAnOrderWithoutAProviderGetsNoRow(): void
    {
        $order = $this->orderWithShipping(0.0, []);

        $detail = new RecordOrderShippingDetailsAction(order: $order, shipping: [], customerAmount: 0.0)
            ->execute();

        $this->assertNull($detail);
        $this->assertCount(0, $order->shippingDetails()->get());
    }

    public function testADetailOfAnotherCompanysTierIsNotLinked(): void
    {
        $this->createShippingTier(Companies::factory()->create());
        $order = $this->orderWithShipping(110.0, $this->tierShipping(carrierAmount: 100.0));

        $detail = $this->record($order, $this->tierShipping(carrierAmount: 100.0), 110.0);

        $this->assertNull($detail->shipping_tiers_id);
    }

    public function testAFreeShippingRuleOfAnotherCompanyIsNotLinked(): void
    {
        $foreignRule = $this->createFreeShippingRule(Companies::factory()->create());
        $shipping = ['free_shipping_rule_id' => $foreignRule->getId(), ...$this->plainShipping()];
        $order = $this->orderWithShipping(100.0, $shipping);

        $this->assertNull($this->record($order, $shipping, 100.0)->free_shipping_rules_id);
    }

    public function testADeletedFreeShippingRuleStaysLinked(): void
    {
        $rule = $this->createFreeShippingRule($this->company);
        $rule->delete();
        $shipping = ['free_shipping_rule_id' => $rule->getId(), ...$this->plainShipping()];
        $order = $this->orderWithShipping(100.0, $shipping);

        $this->assertSame($rule->getId(), $this->record($order, $shipping, 100.0)->free_shipping_rules_id);
    }

    public function testTheBackfillSkipsAnOrderWithBrokenMetadataAndGoesOn(): void
    {
        $broken = $this->orderWithShipping(100.0, ['provider' => ['not a name'], 'quoted_at' => '2026-03-15T10:00:00+00:00']);
        $valid = $this->orderWithShipping(100.0, $this->plainShipping());

        new BackfillOrderShippingDetailsAction(app(Apps::class), 10)->execute();

        $this->assertCount(0, $broken->shippingDetails()->get());
        $this->assertCount(1, $valid->shippingDetails()->get());
    }

    public function testDeletingTheOrderSoftDeletesItsShippingRows(): void
    {
        $order = $this->orderWithShipping(100.0, $this->plainShipping());
        $detail = $this->record($order, $this->plainShipping(), 100.0);

        $order->delete();

        $this->assertSame(
            1,
            (int) OrderShippingDetail::query()->withoutGlobalScopes()->whereKey($detail->getId())->where('is_deleted', 1)->count()
        );
    }

    public function testTheBackfillCreatesRowsFromMetadataOnceAndSkipsOrdersWithoutShipping(): void
    {
        $withShipping = $this->orderWithShipping(110.0, $this->tierShipping(carrierAmount: 100.0));
        $withoutShipping = $this->orderWithShipping(0.0, []);
        $this->createShippingTier($this->company);

        $first = new BackfillOrderShippingDetailsAction(app(Apps::class), 10)->execute();
        $second = new BackfillOrderShippingDetailsAction(app(Apps::class), 10)->execute();

        $this->assertGreaterThanOrEqual(1, $first);
        $this->assertSame(0, $second);
        $detail = $withShipping->shippingDetails()->firstOrFail();
        $this->assertSame('110.00', $detail->customer_amount);
        $this->assertSame('100.00', $detail->carrier_amount);
        $this->assertNotNull($detail->shipping_tiers_id);
        $this->assertCount(0, $withoutShipping->shippingDetails()->get());
    }

    public function testATierRowRebuiltWithoutItsCostIsUnknownAndLeftOutOfTheMarginReport(): void
    {
        $this->createShippingTier($this->company);
        $shipping = ShippingConditionEnum::withoutTierCost($this->tierShipping(carrierAmount: 100.0));
        $order = $this->orderWithShipping(110.0, $shipping);

        new BackfillOrderShippingDetailsAction(app(Apps::class), 10)->execute();

        $detail = $order->shippingDetails()->firstOrFail();
        $this->assertSame('110.00', $detail->customer_amount);
        $this->assertNull($detail->carrier_amount);
        $this->assertNull($detail->margin());
        $this->assertSame([], $this->report());
    }

    public function testTheBackfillSkipsShippingMetadataThatCheckoutDidNotWrite(): void
    {
        $sentByTheShopper = $this->plainShipping();
        unset($sentByTheShopper['quoted_at']);
        $order = $this->orderWithShipping(100.0, $sentByTheShopper);

        new BackfillOrderShippingDetailsAction(app(Apps::class), 10)->execute();

        $this->assertCount(0, $order->shippingDetails()->get());
    }

    public function testTheBackfilledRowKeepsTheOrderCreationDate(): void
    {
        $order = $this->orderWithShipping(100.0, $this->plainShipping());
        Order::query()->whereKey($order->getId())->update(['created_at' => '2026-03-15 10:00:00']);

        new BackfillOrderShippingDetailsAction(app(Apps::class), 10)->execute();

        $this->assertSame('2026-03-15', $order->shippingDetails()->firstOrFail()->created_at->toDateString());
    }

    public function testTheMarginReportGroupsByMonthCarrierTierAndRuleAndComputesTheMarginInSql(): void
    {
        $tier = $this->createShippingTier($this->company);
        $rule = $this->createFreeShippingRule($this->company, ['services' => ['tier:standard']]);
        $this->detailRow(
            service: 'fake-a:std',
            customerAmount: 110.0,
            carrierAmount: 100.0,
            createdAt: '2026-01-10 10:00:00',
            tierId: $tier->getId(),
        );
        $this->detailRow(
            service: 'fake-a:std',
            customerAmount: 120.0,
            carrierAmount: 100.0,
            createdAt: '2026-01-20 10:00:00',
            tierId: $tier->getId(),
        );
        $this->detailRow(
            service: 'fake-a:std',
            customerAmount: 0.0,
            carrierAmount: 100.0,
            createdAt: '2026-01-25 10:00:00',
            tierId: $tier->getId(),
            ruleId: $rule->getId(),
        );
        $this->detailRow(
            service: 'fake-b:fast',
            customerAmount: 90.0,
            carrierAmount: 80.0,
            createdAt: '2026-02-02 10:00:00',
        );
        $other = Companies::factory()->create();
        $this->detailRow(
            service: 'fake-a:std',
            customerAmount: 500.0,
            carrierAmount: 1.0,
            createdAt: '2026-01-10 10:00:00',
            companyId: $other->getId(),
        );

        $rows = collect($this->report())->keyBy(
            fn (array $row): string => implode('|', [$row['month'], $row['carrier'], $row['tier'] ?? '-', $row['free_shipping_rule_id'] ?? '-'])
        );

        $this->assertCount(3, $rows);
        $paid = $rows['2026-01|fake-a|standard|-'];
        $this->assertSame(2, $paid['shipments']);
        $this->assertSame(230.0, $paid['customer_total']);
        $this->assertSame(200.0, $paid['carrier_total']);
        $this->assertSame(30.0, $paid['margin']);
        $free = $rows['2026-01|fake-a|standard|' . $rule->getId()];
        $this->assertSame(-100.0, $free['margin']);
        $this->assertSame($rule->name, $free['free_shipping_rule_name']);
        $this->assertSame(10.0, $rows['2026-02|fake-b|-|-']['margin']);
    }

    public function testTheMarginReportHonoursTheDateRange(): void
    {
        $this->detailRow(
            service: 'fake-a:std',
            customerAmount: 110.0,
            carrierAmount: 100.0,
            createdAt: '2026-01-10 10:00:00',
        );
        $this->detailRow(
            service: 'fake-a:std',
            customerAmount: 110.0,
            carrierAmount: 100.0,
            createdAt: '2026-02-10 10:00:00',
        );

        $rows = new GetShippingMarginReportAction(
            app: app(Apps::class),
            company: $this->company,
            from: Carbon::parse('2026-02-01'),
            to: Carbon::parse('2026-02-28')->endOfDay(),
        )->execute();

        $this->assertCount(1, $rows);
        $this->assertSame('2026-02', $rows[0]['month']);
    }

    #[DataProvider('cancelledOrders')]
    public function testACancelledOrderCountsInTheMarginReportOnlyWhenTheCarrierBilledIt(
        string $slug,
        array $overrides
    ): void {
        $order = $this->deliveryOrder($this->company, $slug, ['currency' => 'DOP', ...$overrides]);
        $detail = $this->record($order, $this->plainShipping(), 110.0);

        $this->assertSame([], $this->report());

        $detail->carrier_charge = 90.0;
        $detail->save();

        $this->assertSame(1, $this->report()[0]['shipments']);
    }

    public static function cancelledOrders(): array
    {
        return [
            'moved to the cancelled status' => ['cancelled', []],
            'closed as canceled' => ['verifying', ['status' => 'canceled']],
        ];
    }

    private function report(): array
    {
        return new GetShippingMarginReportAction(app(Apps::class), $this->company)->execute();
    }

    private function record(Order $order, array $shipping, float $customerAmount): OrderShippingDetail
    {
        return new RecordOrderShippingDetailsAction($order, $shipping, $customerAmount)->execute();
    }

    private function orderWithShipping(float $shippingPrice, array $shipping): Order
    {
        return $this->deliveryOrder($this->company, 'verifying', [
            'metadata' => $shipping === [] ? [] : ['shipping' => $shipping],
            'shipping_price_gross_amount' => $shippingPrice,
            'shipping_price_net_amount' => $shippingPrice,
            'currency' => 'DOP',
        ]);
    }

    private function plainShipping(): array
    {
        return [
            'provider' => 'fake-a',
            'service' => 'std',
            'quoted_amount' => 100.0,
            'currency' => 'DOP',
            'quoted_at' => '2026-03-15T10:00:00+00:00',
        ];
    }

    private function tierShipping(float $carrierAmount): array
    {
        return [
            ...$this->plainShipping(),
            'quoted_amount' => $carrierAmount,
            'carrier_amount' => $carrierAmount,
            'shipping_tier' => 'standard',
            'shipping_tier_name' => 'Standard',
        ];
    }

    private function detailRow(
        string $service,
        float $customerAmount,
        float $carrierAmount,
        string $createdAt,
        ?int $tierId = null,
        ?int $ruleId = null,
        ?int $companyId = null,
    ): OrderShippingDetail {
        return OrderShippingDetail::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $companyId ?? $this->company->getId(),
            'orders_id' => 0,
            'shipping_tiers_id' => $tierId,
            'shipping_service' => $service,
            'customer_amount' => $customerAmount,
            'carrier_amount' => $carrierAmount,
            'currency' => 'DOP',
            'free_shipping_rules_id' => $ruleId,
            'free_shipping_reason' => $ruleId === null ? null : 'threshold',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
