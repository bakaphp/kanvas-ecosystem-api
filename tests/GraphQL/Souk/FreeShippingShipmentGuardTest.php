<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\Souk\Shipping\Actions\ApplyShippingQuoteToCartAction;
use Tests\Souk\Concerns\CreatesFreeShippingRules;

class FreeShippingShipmentGuardTest extends ShippingOrderBase
{
    use CreatesFreeShippingRules;

    protected function tearDown(): void
    {
        $this->deleteFreeShippingRules($this->company);

        parent::tearDown();
    }

    public function testQuotesForAnEmptyCartStayEmptyWithARuleActive(): void
    {
        $this->createFreeShippingRule($this->company);

        $response = $this->quotesResponse('US');

        $this->assertNull($response->json('errors'));
        $this->assertSame([], $response->json('data.shippingQuotes'));
    }

    public function testQuotesForAnUnmappedCountryStayEmptyWithARuleActive(): void
    {
        $this->createFreeShippingRule($this->company);
        $this->addToCart()->assertSuccessful();

        $response = $this->quotesResponse('ZZ');

        $this->assertNull($response->json('errors'));
        $this->assertSame([], $response->json('data.shippingQuotes'));
    }

    public function testApplyingAServiceOnAnEmptyCartKeepsTheUnavailableMessageWithARuleActive(): void
    {
        $this->createFreeShippingRule($this->company);

        $response = $this->applyShippingQuote('ems');

        $this->assertSame(ApplyShippingQuoteToCartAction::UNAVAILABLE_MESSAGE, $response->json('errors.0.message'));
        $this->assertNull($this->cartShipping());
    }

    private function quotesResponse(string $country): TestResponse
    {
        return $this->graphQL('
            query shippingQuotes($destination: ShippingDestinationInput!) {
                shippingQuotes(destination: $destination) {
                    service_code
                }
            }
        ', ['destination' => ['country' => $country, 'city' => 'Miami']], [], $this->cartHeaders());
    }
}
