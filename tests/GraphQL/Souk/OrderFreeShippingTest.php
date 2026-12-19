<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Baka\Support\Money;
use PHPUnit\Framework\Attributes\Group;
use Tests\Souk\Concerns\CreatesFreeShippingRules;

#[Group('serial')]
class OrderFreeShippingTest extends ShippingOrderBase
{
    use CreatesFreeShippingRules;

    protected function tearDown(): void
    {
        $this->deleteFreeShippingRules($this->company);

        parent::tearDown();
    }

    public function testAnOrderOverTheMinimumShipsFreeAndKeepsTheReasonAndCarrierPrice(): void
    {
        $this->addToCart()->assertSuccessful();
        [$service, $carrierPrice] = $this->cheapestQuote();
        $this->setMinimumSubtotal(50);
        $this->applyShippingQuote($service)->assertSuccessful();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals(0.0, (float) $order->shipping_price_net_amount);
        $this->assertSame('inposdom', $order->metadata['shipping']['provider']);
        $this->assertSame($service, $order->metadata['shipping']['service']);
        $this->assertSame('threshold', $order->metadata['shipping']['free_shipping_reason']);
        $this->assertSame('Over minimum', $order->metadata['shipping']['free_shipping_rule_name']);
        $this->assertIsInt($order->metadata['shipping']['free_shipping_rule_id']);
        $this->assertEquals($carrierPrice, $order->metadata['shipping']['carrier_amount']);
        $this->assertEquals($carrierPrice, $order->metadata['shipping']['quoted_amount']);
        $this->assertEquals(
            Money::of($order->total_gross_amount)->minus(Money::of($order->tax_amount))->toFloat(),
            $order->getTotalDueAmount()
        );
    }

    public function testAnOrderUnderTheMinimumPaysTheCarrierPriceWithoutTheFreeShippingKeys(): void
    {
        $this->addToCart()->assertSuccessful();
        [$service, $carrierPrice] = $this->cheapestQuote();
        $this->setMinimumSubtotal(5000);
        $this->applyShippingQuote($service)->assertSuccessful();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals($carrierPrice, (float) $order->shipping_price_net_amount);
        $this->assertArrayNotHasKey('free_shipping_reason', $order->metadata['shipping']);
        $this->assertArrayNotHasKey('carrier_amount', $order->metadata['shipping']);
        $this->assertArrayNotHasKey('free_shipping_rule_id', $order->metadata['shipping']);
        $this->assertArrayNotHasKey('free_shipping_rule_name', $order->metadata['shipping']);
    }

    public function testTheRuleRemovedAfterQuotingChargesTheCarrierPriceAtOrderCreation(): void
    {
        $this->addToCart()->assertSuccessful();
        [$service, $carrierPrice] = $this->cheapestQuote();
        $this->setMinimumSubtotal(50);
        $this->applyShippingQuote($service)->assertSuccessful();
        $this->deleteFreeShippingRules($this->company);

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals($carrierPrice, (float) $order->shipping_price_net_amount);
        $this->assertArrayNotHasKey('free_shipping_reason', $order->metadata['shipping']);
    }

    private function setMinimumSubtotal(float $minimum): void
    {
        $this->createFreeShippingRule(
            $this->company,
            ['min_subtotal' => [strtoupper($this->region->currency->code) => $minimum]],
            ['name' => 'Over minimum']
        );
    }

    private function cheapestQuote(): array
    {
        $quote = collect($this->shippingQuotes())->sortBy('amount')->first();

        return [(string) $quote['service_code'], (float) $quote['amount']];
    }
}
