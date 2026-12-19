<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\Souk\Discounts\Models\Discount;
use Kanvas\Souk\Discounts\Models\DiscountType;
use PHPUnit\Framework\Attributes\Group;
use Tests\Souk\Concerns\CreatesFreeShippingRules;

#[Group('serial')]
class CartFreeShippingCouponTest extends ShippingOrderBase
{
    use CreatesFreeShippingRules;

    protected function tearDown(): void
    {
        $this->deleteFreeShippingRules($this->company);

        parent::tearDown();
    }

    public function testApplyingAndRemovingTheCouponReprices(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();
        $discount = $this->freeShippingDiscount();

        $this->updateCodes([$discount->code])->assertSuccessful();

        $this->assertSame(0.0, $this->shippingValue());
        $attributes = $this->cartShipping()['attributes'];
        $this->assertSame('coupon', $attributes['free_shipping_reason']);
        $this->assertEquals($carrierPrice, $attributes['carrier_amount']);
        $this->assertEquals($carrierPrice, $attributes['quoted_amount']);

        $this->updateCodes([])->assertSuccessful();

        $this->assertEquals($carrierPrice, $this->shippingValue());
        $this->assertArrayNotHasKey('free_shipping_reason', $this->cartShipping()['attributes']);
    }

    public function testTheCouponDoesNotChangeTheSubtotal(): void
    {
        $this->addToCart()->assertSuccessful();
        $before = (float) $this->updateCodes([])->json('data.cartDiscountCodesUpdate.subtotal');

        $after = (float) $this->updateCodes([$this->freeShippingDiscount()->code])
            ->json('data.cartDiscountCodesUpdate.subtotal');

        $this->assertGreaterThan(0, $before);
        $this->assertSame($before, $after);
    }

    public function testWithoutARuleTheCouponFreesTheCheapestServiceOnly(): void
    {
        $this->addToCart()->assertSuccessful();
        $priced = $this->shippingQuotes();
        $cheapest = $this->cheapestService();
        $other = collect($priced)->keys()->first(fn (string $service): bool => $service !== $cheapest);

        $this->updateCodes([$this->freeShippingDiscount()->code])->assertSuccessful();
        $quotes = $this->shippingQuotes();

        $this->assertSame(0.0, (float) $quotes[$cheapest]['amount']);
        $this->assertEquals($priced[$other]['amount'], $quotes[$other]['amount']);
    }

    public function testTheNamedRuleCountriesStillApplyToTheCoupon(): void
    {
        $rule = $this->createFreeShippingRule($this->company, ['countries' => ['DO']]);
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();

        $this->updateCodes([$this->freeShippingDiscount(['free_shipping_rule_id' => $rule->getId()])->code])
            ->assertSuccessful();

        $this->assertEquals($carrierPrice, $this->shippingValue());
    }

    public function testTheNamedRuleAppliesWithoutItsMinimumAndLeavesItsTraceOnTheOrder(): void
    {
        $currency = strtoupper($this->region->currency->code);
        $rule = $this->createFreeShippingRule(
            $this->company,
            ['min_subtotal' => [$currency => 1000000]],
            ['name' => 'Coupon rule']
        );
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();

        $this->updateCodes([$this->freeShippingDiscount(['free_shipping_rule_id' => $rule->getId()])->code])
            ->assertSuccessful();
        $attributes = $this->cartShipping()['attributes'];
        $shippingValue = $this->shippingValue();
        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertSame(0.0, $shippingValue);
        $this->assertSame('coupon', $attributes['free_shipping_reason']);
        $this->assertSame($rule->getId(), $attributes['free_shipping_rule_id']);
        $this->assertSame('Coupon rule', $attributes['free_shipping_rule_name']);
        $this->assertSame('coupon', $order->metadata['shipping']['free_shipping_reason']);
        $this->assertSame($rule->getId(), $order->metadata['shipping']['free_shipping_rule_id']);
        $this->assertSame('Coupon rule', $order->metadata['shipping']['free_shipping_rule_name']);
    }

    public function testACouponWithoutARuleLeavesBothRuleKeysNullOnTheOrder(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $this->updateCodes([$this->freeShippingDiscount()->code])->assertSuccessful();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertSame('coupon', $order->metadata['shipping']['free_shipping_reason']);
        $this->assertArrayHasKey('free_shipping_rule_id', $order->metadata['shipping']);
        $this->assertNull($order->metadata['shipping']['free_shipping_rule_id']);
        $this->assertNull($order->metadata['shipping']['free_shipping_rule_name']);
    }

    public function testACouponOverItsUsageLimitIsRefusedAndShippingKeepsItsPrice(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();
        $discount = $this->freeShippingDiscount(['usage_limit' => 1, 'usage_count' => 1]);

        $response = $this->updateCodes([$discount->code]);

        $this->assertStringContainsString($discount->code, $response->json('errors.0.message'));
        $this->assertEquals($carrierPrice, $this->shippingValue());
    }

    public function testACouponWithAValueStillDiscountsNothingOnTheOrder(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $discount = $this->freeShippingDiscount(['value' => 100, 'is_percentage' => true]);
        $this->updateCodes([$discount->code])->assertSuccessful();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals(0.0, (float) $order->shipping_price_net_amount);
        $this->assertEquals(0.0, $order->appliedDiscountAmount());
        $this->assertGreaterThan(0, (float) $order->total_net_amount);
        $this->assertSame(1, (int) $discount->fresh()->usage_count);
    }

    public function testACouponStopsFreeingShippingWhenItsOwnMinimumNoLongerHolds(): void
    {
        $this->addToCart(2)->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $subtotal = (float) $this->updateCodes([])->json('data.cartDiscountCodesUpdate.subtotal');
        $discount = $this->freeShippingDiscount(['min_order_value' => $subtotal]);
        $this->updateCodes([$discount->code])->assertSuccessful();
        $freeBefore = $this->shippingValue();

        $this->updateCartQuantity(-1)->assertSuccessful();

        $this->assertSame(0.0, $freeBefore);
        $this->assertGreaterThan(0.0, $this->shippingValue());
        $this->assertArrayNotHasKey('free_shipping_reason', $this->cartShipping()['attributes']);
    }

    public function testACouponDeactivatedBeforeCheckoutPaysTheCarrierPrice(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();
        $discount = $this->freeShippingDiscount();
        $this->updateCodes([$discount->code])->assertSuccessful();
        $freeBefore = $this->shippingValue();
        $discount->forceFill(['is_active' => false])->save();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertSame(0.0, $freeBefore);
        $this->assertEquals($carrierPrice, (float) $order->shipping_price_net_amount);
        $this->assertArrayNotHasKey('free_shipping_reason', $order->metadata['shipping']);
        $this->assertSame(0, (int) $discount->fresh()->usage_count);
    }

    public function testACouponAtItsUsageLimitBeforeCheckoutPaysTheCarrierPrice(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();
        $discount = $this->freeShippingDiscount(['usage_limit' => 1]);
        $this->updateCodes([$discount->code])->assertSuccessful();
        $discount->forceFill(['usage_count' => 1])->save();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals($carrierPrice, (float) $order->shipping_price_net_amount);
        $this->assertSame(1, (int) $discount->fresh()->usage_count);
    }

    public function testACouponNamingARuleThatDoesNotApplyRecordsNoRedemption(): void
    {
        $rule = $this->createFreeShippingRule($this->company, ['countries' => ['DO']]);
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();
        $discount = $this->freeShippingDiscount(['free_shipping_rule_id' => $rule->getId(), 'usage_limit' => 1]);
        $this->updateCodes([$discount->code])->assertSuccessful();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals($carrierPrice, (float) $order->shipping_price_net_amount);
        $this->assertSame(0, (int) $discount->fresh()->usage_count);
        $this->assertSame(0, $order->orderDiscounts()->count());
    }

    public function testAFailedRequoteKeepsTheSelectedCarrierAndTheCouponOnAnUpdate(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $discount = $this->freeShippingDiscount();
        $this->updateCodes([$discount->code])->assertSuccessful();
        $this->failEveryRequote();

        $removed = $this->updateCodes([]);
        $shipping = $this->cartShipping();
        $this->configureRateCards();
        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertNotNull($removed->json('errors.0.message'));
        $this->assertSame('inposdom', $shipping['attributes']['provider']);
        $this->assertSame('coupon', $shipping['attributes']['free_shipping_reason']);
        $this->assertSame('inposdom', $order->metadata['shipping']['provider']);
        $this->assertSame('coupon', $order->metadata['shipping']['free_shipping_reason']);
        $this->assertSame(1, (int) $discount->fresh()->usage_count);
    }

    public function testAFailedRequoteOnAnInvalidCodeKeepsTheSelectedCarrier(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $carrierPrice = $this->shippingValue();
        $this->failEveryRequote();

        $response = $this->updateCodes(['NOT-A-CODE']);
        $shipping = $this->cartShipping();

        $this->assertNotNull($response->json('errors.0.message'));
        $this->assertSame('inposdom', $shipping['attributes']['provider']);
        $this->assertEquals($carrierPrice, (float) ltrim($shipping['value'], '+'));
    }

    public function testAFailedRequoteRefusesAnOrdinaryCouponAndKeepsTheCartAsItWas(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote($this->cheapestService())->assertSuccessful();
        $discount = $this->percentageDiscount();
        $before = $this->cartState();
        $this->failEveryRequote();

        $applied = $this->updateCodes([$discount->code]);

        $this->assertNotNull($applied->json('errors.0.message'));
        $this->assertSame('inposdom', $before['shipping']['attributes']['provider']);
        $this->assertSame([], $before['discounts']);
        $this->assertSame($before, $this->cartState());
    }

    private function cartState(): array
    {
        return $this->graphQL('
            query {
                cart {
                    total
                    discounts {
                        code
                    }
                    shipping {
                        value
                        attributes
                    }
                }
            }
        ', [], [], $this->cartHeaders())->json('data.cart');
    }

    private function failEveryRequote(): void
    {
        $this->configureRateCards(function (array $cards): array {
            foreach ($cards['inposdom']['services'] as &$service) {
                $service['currency'] = $this->region->currency->code === 'JPY' ? 'USD' : 'JPY';
            }

            return $cards;
        });
    }

    private function percentageDiscount(): Discount
    {
        $type = DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage discount']);

        return $this->createFreeShippingCoupon($this->company, [
            'discount_type_id' => $type->getId(),
            'value' => 10,
            'is_percentage' => true,
        ]);
    }

    private function cheapestService(): string
    {
        return (string) collect($this->shippingQuotes())->sortBy('amount')->keys()->first();
    }

    private function shippingValue(): float
    {
        return (float) ltrim($this->cartShipping()['value'], '+');
    }

    private function updateCodes(array $codes): TestResponse
    {
        return $this->graphQL('
            mutation cartDiscountCodesUpdate($discountCodes: [String!]!) {
                cartDiscountCodesUpdate(discountCodes: $discountCodes) {
                    subtotal
                    total
                }
            }
        ', ['discountCodes' => $codes], [], $this->cartHeaders());
    }

    private function freeShippingDiscount(array $extra = []): Discount
    {
        return $this->createFreeShippingCoupon($this->company, $extra);
    }
}
