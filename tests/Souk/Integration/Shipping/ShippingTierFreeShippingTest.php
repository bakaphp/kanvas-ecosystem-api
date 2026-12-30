<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Locations\Models\Countries;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\Actions\ListShippingServicesAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ApplyFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\UpdateFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ValidateFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRule as FreeShippingRuleData;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRuleEvaluator;
use Kanvas\Souk\Shipping\Tiers\Actions\ApplyShippingTierToCartAction;
use Kanvas\Souk\Shipping\Tiers\Actions\GetCartShippingTierQuotesAction;
use Kanvas\Souk\Shipping\Tiers\Actions\UpdateShippingTierAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\BuildsShippingCart;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\Souk\Concerns\CreatesShippingTiers;
use Tests\Souk\Support\FakeShippingRateProvider;
use Tests\TestCase;
use Wearepixel\Cart\Cart;

final class ShippingTierFreeShippingTest extends TestCase
{
    use BuildsShippingCart;
    use CreatesFreeShippingRules;
    use CreatesShippingTiers;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'ecosystem', 'commerce'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeShippingProviders(['fake-a', 'fake-b']);
    }

    public function testARuleFreeingStandardLeavesExpressPriced(): void
    {
        $company = $this->companyWithTwoTiers();
        $this->createFreeShippingRule($company, ['services' => ['tier:standard']]);

        $byTier = $this->tierQuotesByCode($company);

        $this->assertSame(0.0, $byTier['standard']->customerAmount);
        $this->assertSame(100.0, $byTier['standard']->carrierAmount());
        $this->assertSame(250.0, $byTier['express']->customerAmount);
        $this->assertSame([], $byTier['express']->freeShipping);
    }

    public function testAFreeTierCartConditionChargesNothingAndKeepsTheCarrierAmountAndTheRule(): void
    {
        $company = $this->companyWithTwoTiers();
        $rule = $this->createFreeShippingRule($company, ['services' => ['tier:standard']], ['name' => 'Standard is free']);
        $cart = $this->cartWithOneItem();

        $condition = $this->applyTier($company, $cart, 'standard');

        $attributes = $condition->getAttributes();
        $this->assertSame('+0', (string) $condition->getValue());
        $this->assertSame('standard', $attributes[ShippingConditionEnum::TIER->value]);
        $this->assertSame(100.0, $attributes[ShippingConditionEnum::CARRIER_AMOUNT->value]);
        $this->assertSame(100.0, $attributes[ShippingConditionEnum::QUOTED_AMOUNT->value]);
        $this->assertSame('threshold', $attributes[ShippingConditionEnum::FREE_SHIPPING_REASON->value]);
        $this->assertSame($rule->getId(), $attributes[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
        $this->assertSame('Standard is free', $attributes[ShippingConditionEnum::FREE_SHIPPING_RULE_NAME->value]);
        $this->assertSame('fake-a', $attributes[ShippingConditionEnum::PROVIDER->value]);
    }

    public function testAFreeTierKeepsItsTransitWindow(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote(
            'fake-a',
            'std',
            100.0,
            transitMinDays: 2,
            transitMaxDays: 5,
        )];
        $this->createFreeShippingRule($company, ['services' => ['tier:standard']]);

        $quote = $this->tierQuotesByCode($company)['standard'];

        $this->assertSame(0.0, $quote->customerAmount);
        $this->assertSame(2, $quote->quote->transitMinDays);
        $this->assertSame(5, $quote->quote->transitMaxDays);
    }

    public function testARuleNamingAProviderServiceFreesTheTierThatChoseIt(): void
    {
        $company = $this->companyWithTwoTiers();
        $this->createFreeShippingRule($company, ['services' => ['fake-b:fast']]);

        $byTier = $this->tierQuotesByCode($company);

        $this->assertSame(100.0, $byTier['standard']->customerAmount);
        $this->assertSame(0.0, $byTier['express']->customerAmount);
    }

    public function testACheapestRuleFreesOnlyTheCheapestTier(): void
    {
        $company = $this->companyWithTwoTiers();
        $this->createFreeShippingRule($company, ['services' => ['cheapest']]);

        $byTier = $this->tierQuotesByCode($company);

        $this->assertSame(0.0, $byTier['standard']->customerAmount);
        $this->assertSame(250.0, $byTier['express']->customerAmount);
    }

    public function testACouponNamingATierRuleFreesThatTier(): void
    {
        $company = $this->companyWithTwoTiers();
        $rule = $this->createFreeShippingRule($company, ['services' => ['tier:express']]);
        $coupon = $this->createFreeShippingCoupon($company, ['free_shipping_rule_id' => $rule->getId()]);
        $cart = $this->cartWithOneItem();
        $cart->condition(ApplyFreeShippingRuleAction::couponMarker($coupon));

        $byTier = $this->tierQuotesByCode($company, $cart);

        $this->assertSame(100.0, $byTier['standard']->customerAmount);
        $this->assertSame(0.0, $byTier['express']->customerAmount);
        $this->assertSame('coupon', $byTier['express']->freeShipping[ShippingConditionEnum::FREE_SHIPPING_REASON->value]);
    }

    public function testATierRuleNeverFreesARawQuote(): void
    {
        $evaluator = new FreeShippingRuleEvaluator(services: ['tier:standard']);

        $this->assertTrue($evaluator->coversService('fake-a', 'std', 'standard'));
        $this->assertTrue($evaluator->coversService('fake-a', 'std', 'STANDARD'));
        $this->assertFalse($evaluator->coversService('fake-a', 'std', 'express'));
        $this->assertFalse($evaluator->coversService('fake-a', 'std'));
    }

    public function testTierPricingIsUntouchedWithoutRules(): void
    {
        $company = $this->companyWithTwoTiers();

        $byTier = $this->tierQuotesByCode($company);

        $this->assertSame(100.0, $byTier['standard']->customerAmount);
        $this->assertSame([], $byTier['standard']->freeShipping);
    }

    public function testARuleMayNameATierOfTheCompany(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTier($company);

        $this->validate($company, ['tier:standard', 'cheapest']);

        $this->addToAssertionCount(1);
    }

    public function testARuleNamingAnUnknownTierIsRefused(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTier($company);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown shipping tier "express"');

        $this->validate($company, ['tier:express']);
    }

    public function testARuleCannotNameAnotherCompanysTier(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTier($this->companyWithCarrierIntegration());

        $this->expectException(ValidationException::class);

        $this->validate($company, ['tier:standard']);
    }

    public function testADeletedTierCannotBeNamed(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTier($company)->delete();

        $this->expectException(ValidationException::class);

        $this->validate($company, ['tier:standard']);
    }

    public function testARuleKeepsWorkingWhenItsTierCodeChanges(): void
    {
        $company = $this->companyWithTwoTiers();
        $rule = $this->createFreeShippingRule($company, ['services' => ['tier:standard', 'fake-b:fast']]);
        $tier = ShippingTier::findByCode(app(Apps::class)->getId(), $company->getId(), 'standard');

        $this->renameTier($company, $tier, 'economy');

        $this->assertSame(['tier:economy', 'fake-b:fast'], $rule->refresh()->services);
    }

    public function testTwoOverlappingRenamesLeaveTheRuleOnTheStoredCode(): void
    {
        $company = $this->companyWithTwoTiers();
        $rule = $this->createFreeShippingRule($company, ['services' => ['tier:standard']]);
        $first = ShippingTier::findByCode(app(Apps::class)->getId(), $company->getId(), 'standard');
        $second = ShippingTier::query()->findOrFail($first->getId());

        $this->renameTier($company, $first, 'economy');
        $this->renameTier($company, $second, 'basic');

        $this->assertSame('basic', ShippingTier::query()->findOrFail($first->getId())->code);
        $this->assertSame(['tier:basic'], $rule->refresh()->services);
    }

    public function testARuleNamingADeletedTierCanStillBeTurnedOff(): void
    {
        $company = $this->companyWithTwoTiers();
        $rule = $this->createFreeShippingRule($company, ['services' => ['tier:standard']]);
        ShippingTier::findByCode(app(Apps::class)->getId(), $company->getId(), 'standard')->delete();

        $updated = new UpdateFreeShippingRuleAction(
            $rule,
            FreeShippingRuleData::forUpdate(
                $rule,
                app(Apps::class),
                $company,
                auth()->user(),
                ['is_active' => false]
            )
        )->execute();

        $this->assertFalse($updated->is_active);
        $this->assertSame(['tier:standard'], $updated->services);
    }

    public function testTheRulePickerListsTheActiveTiersNextToTheServices(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTier($company, 'standard', 1);
        $this->createShippingTier($company, 'express', 2);
        $this->createShippingTier(
            $company,
            'hidden',
            3,
            isActive: false,
        );
        $this->createShippingTier($this->companyWithCarrierIntegration(), 'other', 1);

        $services = new ListShippingServicesAction(app(Apps::class), $company)->execute();

        $this->assertSame(
            ['tier:standard', 'tier:express'],
            array_map(fn (ShippingService $service): string => $service->code(), $services)
        );
        $this->assertSame('Standard', $services[0]->serviceName);
    }

    private function renameTier(Companies $company, ShippingTier $tier, string $code): void
    {
        new UpdateShippingTierAction(
            $tier,
            ShippingTierData::forUpdate(
                $tier,
                app(Apps::class),
                $company,
                auth()->user(),
                ['code' => $code]
            )
        )->execute();
    }

    private function companyWithTwoTiers(): Companies
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company, 'standard', 1), ['services' => ['fake-a:std']]);
        $this->createShippingTierOffer(
            $this->createShippingTier($company, 'express', 2),
            ['services' => ['fake-b:fast'], 'pricing_mode' => 'fixed', 'prices' => ['DOP' => 250]]
        );
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        FakeShippingRateProvider::$quotes['fake-b'] = [$this->fakeCarrierQuote('fake-b', 'fast', 180.0)];

        return $company;
    }

    private function tierQuotesByCode(Companies $company, ?Cart $cart = null): array
    {
        Countries::firstOrCreate(['code' => 'us'], ['name' => 'United States']);

        $tierQuotes = new GetCartShippingTierQuotesAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart ?? $this->cartWithOneItem(),
            destination: new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();

        $byTier = [];

        foreach ($tierQuotes as $tierQuote) {
            $byTier[$tierQuote->tier->code] = $tierQuote;
        }

        return $byTier;
    }

    private function validate(Companies $company, array $services): void
    {
        new ValidateFreeShippingRuleAction(
            FreeShippingRuleData::from(app(Apps::class), auth()->user(), $company, [
                'name' => 'Tier rule',
                'services' => $services,
            ])
        )->execute();
    }

    private function applyTier(Companies $company, Cart $cart, string $tier): mixed
    {
        return new ApplyShippingTierToCartAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
            tier: $tier,
            destination: new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();
    }

    private function cartWithOneItem(): Cart
    {
        $variant = $this->variantOfProduct(null, 1.0);

        return $this->shippingCart([[$variant->getId(), 50.0, 1]]);
    }

    private function region(): Regions
    {
        $region = new Regions();
        $region->id = 0;
        $region->setRelation('currency', new Currencies()->forceFill(['code' => 'DOP']));

        return $region;
    }
}
