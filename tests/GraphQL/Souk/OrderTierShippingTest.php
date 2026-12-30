<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Souk\Concerns\CreatesShippingTiers;

#[Group('serial')]
class OrderTierShippingTest extends ShippingOrderBase
{
    use CreatesShippingTiers;

    protected function tearDown(): void
    {
        foreach (['shipping_tier_offers', 'shipping_tiers'] as $table) {
            DB::connection('commerce')->table($table)->where('companies_id', $this->company->getId())->delete();
        }

        parent::tearDown();
    }

    public function testATierOrderKeepsTheCarrierCostInItsShippingDetailsOnly(): void
    {
        $this->addToCart()->assertSuccessful();
        $carrierPrice = (float) $this->shippingQuotes()['ems']['amount'];
        $this->createShippingTierOffer(
            $this->createShippingTier($this->company),
            ['services' => ['inposdom:ems'], 'pricing_mode' => 'carrier_plus', 'markup_percent' => 10]
        );
        $applied = $this->graphQL('
            mutation applyShippingTier($tier: String!, $destination: ShippingDestinationInput!) {
                applyShippingTier(tier: $tier, destination: $destination) {
                    id
                }
            }
        ', ['tier' => 'standard', 'destination' => ['country' => 'US', 'city' => 'Miami']], [], $this->cartHeaders());
        $this->assertNull($applied->json('errors'), (string) $applied->getContent());

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertSame('standard', $order->metadata['shipping']['shipping_tier']);
        $this->assertSame('inposdom', $order->metadata['shipping']['provider']);
        $this->assertArrayNotHasKey('carrier_amount', $order->metadata['shipping']);
        $this->assertArrayNotHasKey('quoted_amount', $order->metadata['shipping']);
        $this->assertGreaterThan($carrierPrice, (float) $order->shipping_price_net_amount);
        $this->assertEquals($carrierPrice, (float) $order->shippingDetails()->firstOrFail()->carrier_amount);
    }
}
