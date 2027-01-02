<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Locations\Models\Countries;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\Actions\ApplyShippingQuoteToCartAction;
use Kanvas\Souk\Shipping\Contracts\ShippingRateProviderInterface;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\Integrations;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\BuildsShippingCart;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\TestCase;
use Wearepixel\Cart\CartCondition;

final class ApplyShippingQuoteFreeShippingTest extends TestCase
{
    use BuildsShippingCart;
    use CreatesFreeShippingRules;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'ecosystem', 'commerce'];

    public function testTheConditionKeepsTheCarrierPriceAndTheReasonWhenTheRuleFrees(): void
    {
        $company = $this->companyWithCarrier(['min_subtotal' => ['USD' => 100]]);
        $variant = $this->variantOfProduct(null, 1.0);

        $condition = $this->applyQuote($company, $variant->getId(), 150.0);

        $attributes = $condition->getAttributes();
        $this->assertSame('+0', (string) $condition->getValue());
        $this->assertSame(35.0, $attributes[ShippingConditionEnum::QUOTED_AMOUNT->value]);
        $this->assertSame(35.0, $attributes[ShippingConditionEnum::CARRIER_AMOUNT->value]);
        $this->assertSame('threshold', $attributes[ShippingConditionEnum::FREE_SHIPPING_REASON->value]);
        $this->assertIsInt($attributes[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
        $this->assertIsString($attributes[ShippingConditionEnum::FREE_SHIPPING_RULE_NAME->value]);
        $this->assertSame(['product_code' => 'N'], $attributes[ShippingConditionEnum::BOOKING_META->value]);
    }

    public function testTheConditionIsUntouchedBelowTheMinimum(): void
    {
        $company = $this->companyWithCarrier(['min_subtotal' => ['USD' => 100]]);
        $variant = $this->variantOfProduct(null, 1.0);

        $condition = $this->applyQuote($company, $variant->getId(), 40.0);

        $attributes = $condition->getAttributes();
        $this->assertSame('+35', (string) $condition->getValue());
        $this->assertSame(35.0, $attributes[ShippingConditionEnum::QUOTED_AMOUNT->value]);
        $this->assertArrayNotHasKey(ShippingConditionEnum::FREE_SHIPPING_REASON->value, $attributes);
        $this->assertArrayNotHasKey(ShippingConditionEnum::CARRIER_AMOUNT->value, $attributes);
    }

    private function applyQuote(Companies $company, int $variantId, float $price): CartCondition
    {
        Countries::firstOrCreate(['code' => 'us'], ['name' => 'United States']);
        app()->bind('shipping_provider.condition-fake', fn () => $this->conditionFakeProvider());
        app()->instance(ShippingProviderFactory::API_PROVIDER_NAMES, ['condition-fake']);
        $region = new Regions();
        $region->setRelation('currency', new Currencies()->forceFill(['code' => 'USD']));
        $cart = $this->shippingCart([[$variantId, $price, 1]]);

        return new ApplyShippingQuoteToCartAction(
            app: app(Apps::class),
            company: $company,
            region: $region,
            cart: $cart,
            provider: 'condition-fake',
            service: 'std',
            destination: new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();
    }

    private function companyWithCarrier(array $rule): Companies
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, $rule);
        $integration = Integrations::firstOrCreate(
            ['name' => IntegrationsEnum::YUSEN->value],
            [
                'apps_id' => 0,
                'handler' => 'Kanvas\\Connectors\\Fixture\\Handlers\\FixtureHandler',
            ]
        );
        $link = IntegrationsCompany::create([
            'companies_id' => $company->getId(),
            'integrations_id' => $integration->getId(),
            'status_id' => 1,
            'region_id' => 1,
        ]);
        $link->is_active = 1;
        $link->is_deleted = 0;
        $link->saveQuietly();

        return $company;
    }

    private function conditionFakeProvider(): ShippingRateProviderInterface
    {
        return new class () implements ShippingRateProviderInterface {
            public function name(): string
            {
                return 'condition-fake';
            }

            public function integration(): ?IntegrationsEnum
            {
                return IntegrationsEnum::YUSEN;
            }

            public function supports(ShipmentRequest $request): bool
            {
                return true;
            }

            public function quote(ShipmentRequest $request): array
            {
                return [
                    new ShippingQuote(
                        provider: 'condition-fake',
                        serviceCode: 'std',
                        serviceName: 'Standard',
                        amount: 35.0,
                        currency: 'USD',
                        bookingMeta: ['product_code' => 'N'],
                    ),
                ];
            }
        };
    }
}
