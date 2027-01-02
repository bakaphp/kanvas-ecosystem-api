<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Locations\Models\Countries;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Cart\Services\CartService;
use Kanvas\Souk\Shipping\Actions\ApplyShippingQuoteToCartAction;
use Kanvas\Souk\Shipping\Actions\GetCartShippingQuotesAction;
use Kanvas\Souk\Shipping\Actions\RequoteCartShippingAction;
use Kanvas\Souk\Shipping\DataTransferObject\Parcel;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\Tiers\Actions\ApplyShippingTierToCartAction;
use Kanvas\Souk\Shipping\Tiers\Actions\GetShippingTierQuotesAction;
use Kanvas\Souk\Shipping\Tiers\Actions\ResolveShippingTierOffersAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierQuote;
use Spatie\LaravelData\DataCollection;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\BuildsShippingCart;
use Tests\Souk\Concerns\CreatesShippingTiers;
use Tests\Souk\Support\FakeShippingRateProvider;
use Tests\TestCase;
use Wearepixel\Cart\Cart;

final class ShippingTierQuotingTest extends TestCase
{
    use BuildsShippingCart;
    use CreatesShippingTiers;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'ecosystem', 'commerce'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeShippingProviders(['fake-a', 'fake-b', 'fake-down']);
    }

    public function testCarrierModePassesTheCheapestAnsweringQuoteThrough(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), ['services' => ['fake-a:std', 'fake-b:std']]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 90.0)];
        FakeShippingRateProvider::$quotes['fake-b'] = [$this->fakeCarrierQuote(
            'fake-b',
            'std',
            40.0,
            transitMinDays: 2,
            transitMaxDays: 4,
        )];

        $tierQuotes = $this->tierQuotes($company);

        $this->assertCount(1, $tierQuotes);
        $this->assertSame('standard', $tierQuotes[0]->tier->code);
        $this->assertSame('fake-b:std', $tierQuotes[0]->serviceKey());
        $this->assertSame(40.0, $tierQuotes[0]->carrierAmount());
        $this->assertSame(40.0, $tierQuotes[0]->customerAmount);
        $this->assertSame('DOP', $tierQuotes[0]->currency());
        $this->assertSame(2, $tierQuotes[0]->quote->transitMinDays);
        $this->assertSame(4, $tierQuotes[0]->quote->transitMaxDays);
    }

    public function testCarrierPlusAddsThePercentageAndTheFixedAmount(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'carrier_plus',
            'markup_percent' => 10,
            'markup_amount' => 5,
            'markup_currency' => 'DOP',
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $tierQuotes = $this->tierQuotes($company);

        $this->assertSame(115.0, $tierQuotes[0]->customerAmount);
        $this->assertSame(100.0, $tierQuotes[0]->carrierAmount());
        $this->assertSame(15.0, $tierQuotes[0]->margin());
    }

    public function testCarrierPlusWithOnlyAPercentageRoundsToTheCent(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'carrier_plus',
            'markup_percent' => 12.5,
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 33.33)];

        $this->assertSame(37.5, $this->tierQuotes($company)[0]->customerAmount);
    }

    public function testACarrierPlusAmountInAnotherCurrencyHidesTheTier(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'carrier_plus',
            'markup_amount' => 5,
            'markup_currency' => 'USD',
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $this->assertSame([], $this->tierQuotes($company));
    }

    public function testFixedModeIgnoresTheCarrierAmountAndKeepsItForTheMargin(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'fixed',
            'prices' => ['DOP' => 150, 'USD' => 3],
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 40.0)];

        $tierQuotes = $this->tierQuotes($company);

        $this->assertSame(150.0, $tierQuotes[0]->customerAmount);
        $this->assertSame(40.0, $tierQuotes[0]->carrierAmount());
        $this->assertSame(110.0, $tierQuotes[0]->margin());
    }

    public function testFixedModeWithoutAPriceInTheRegionCurrencyHidesTheTier(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'fixed',
            'prices' => ['USD' => 3],
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 40.0)];

        $this->assertSame([], $this->tierQuotes($company));
    }

    public function testACountryOffersBeatsARegionOfferAndTheDefault(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $tier = $this->createShippingTier($company);
        $default = $this->createShippingTierOffer($tier, ['pricing_mode' => 'fixed', 'prices' => ['DOP' => 300]]);
        $regionOffer = $this->createShippingTierOffer($tier, [
            'pricing_mode' => 'fixed',
            'prices' => ['DOP' => 200],
            'destinations' => ['region' => [5000]],
        ]);
        $countryOffer = $this->createShippingTierOffer($tier, [
            'pricing_mode' => 'fixed',
            'prices' => ['DOP' => 100],
            'destinations' => ['country' => ['US']],
        ]);

        $this->assertSame($countryOffer->getId(), $this->resolvedOfferId($company, 'us', 5000));
        $this->assertSame($regionOffer->getId(), $this->resolvedOfferId($company, 'do', 5000));
        $this->assertSame($default->getId(), $this->resolvedOfferId($company, 'do', 6000));
    }

    public function testATierWithoutADefaultAndWithoutAMatchIsLeftOut(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), ['destinations' => ['country' => ['DO']]]);

        $this->assertNull($this->resolvedOfferId($company, 'us', 5000));
    }

    public function testInactiveAndDeletedTiersAreNotOffered(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier(
            $company,
            'standard',
            1,
            isActive: false,
        ));
        $deleted = $this->createShippingTier($company, 'express', 2);
        $this->createShippingTierOffer($deleted);
        $deleted->delete();
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 40.0)];

        $this->assertSame([], $this->tierQuotes($company));
    }

    public function testTiersComeBackInPositionOrder(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company, 'express', 2));
        $this->createShippingTierOffer($this->createShippingTier($company, 'standard', 1));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 40.0)];

        $codes = array_map(fn (ShippingTierQuote $quote): string => $quote->tier->code, $this->tierQuotes($company));

        $this->assertSame(['standard', 'express'], $codes);
    }

    public function testATierWhoseProviderIsDownIsHiddenAndTheOthersStay(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company, 'standard', 1), ['services' => ['fake-a:std']]);
        $this->createShippingTierOffer($this->createShippingTier($company, 'express', 2), ['services' => ['fake-down:std']]);
        FakeShippingRateProvider::$down = ['fake-down'];
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 50.0)];

        $tierQuotes = $this->tierQuotes($company);

        $this->assertCount(1, $tierQuotes);
        $this->assertSame('standard', $tierQuotes[0]->tier->code);
    }

    public function testAFailedProviderFallsBackToTheNextAllowedService(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), ['services' => ['fake-down:std', 'fake-b:std']]);
        FakeShippingRateProvider::$down = ['fake-down'];
        FakeShippingRateProvider::$quotes['fake-b'] = [$this->fakeCarrierQuote('fake-b', 'std', 70.0)];

        $this->assertSame('fake-b:std', $this->tierQuotes($company)[0]->serviceKey());
    }

    public function testAServiceSharedByTwoTiersIsQuotedOnce(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company, 'standard', 1), ['services' => ['fake-a:std']]);
        $this->createShippingTierOffer(
            $this->createShippingTier($company, 'express', 2),
            ['services' => ['fake-a:std', 'fake-b:fast']]
        );
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 50.0)];
        FakeShippingRateProvider::$quotes['fake-b'] = [$this->fakeCarrierQuote('fake-b', 'fast', 80.0)];

        $tierQuotes = $this->tierQuotes($company);

        $this->assertCount(2, $tierQuotes);
        $this->assertSame(1, FakeShippingRateProvider::$calls['fake-a']);
        $this->assertSame(1, FakeShippingRateProvider::$calls['fake-b']);
    }

    public function testProvidersNoTierUsesAreNotQuoted(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), ['services' => ['fake-a:std']]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 50.0)];

        $this->tierQuotes($company);

        $this->assertArrayNotHasKey('fake-b', FakeShippingRateProvider::$calls);
        $this->assertArrayNotHasKey('fake-down', FakeShippingRateProvider::$calls);
    }

    public function testACompanyWithoutOffersGetsNoTierQuotesAndNoProviderCall(): void
    {
        $company = $this->companyWithCarrierIntegration();
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 50.0)];

        $this->assertSame([], $this->tierQuotes($company));
        $this->assertSame([], FakeShippingRateProvider::$calls);
    }

    public function testAnotherCompanysTiersAreNeverOffered(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $other = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($other));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 50.0)];

        $this->assertSame([], $this->tierQuotes($company));
    }

    public function testApplyingATierStoresTheTierTheChosenServiceAndTheCarrierAmount(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'carrier_plus',
            'markup_percent' => 10,
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote(
            'fake-a',
            'std',
            100.0,
            transitMaxDays: 3,
        )];

        $condition = $this->applyTier($company, $this->cartWithOneItem(), 'standard');

        $attributes = $condition->getAttributes();
        $this->assertSame('+110', (string) $condition->getValue());
        $this->assertSame('standard', $attributes[ShippingConditionEnum::TIER->value]);
        $this->assertSame('Standard', $attributes[ShippingConditionEnum::TIER_NAME->value]);
        $this->assertSame('Standard', $attributes[ShippingConditionEnum::METHOD_NAME->value]);
        $this->assertSame('fake-a', $attributes[ShippingConditionEnum::PROVIDER->value]);
        $this->assertSame('std', $attributes[ShippingConditionEnum::SERVICE->value]);
        $this->assertSame(100.0, $attributes[ShippingConditionEnum::CARRIER_AMOUNT->value]);
        $this->assertSame(100.0, $attributes[ShippingConditionEnum::QUOTED_AMOUNT->value]);
        $this->assertSame('DOP', $attributes[ShippingConditionEnum::CURRENCY->value]);
        $this->assertSame(['product_code' => 'std'], $attributes[ShippingConditionEnum::BOOKING_META->value]);
        $this->assertNotNull($attributes[ShippingConditionEnum::ESTIMATE_SHIPPING_DATE->value]);
    }

    public function testTheShopperCartHidesTheCarrierCostOfTheAppliedTier(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'carrier_plus',
            'markup_percent' => 10,
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        $this->applyTier($company, $cart, 'standard');

        $shipping = new CartService($cart)->getCart()['shipping'];

        $this->assertSame('+110', (string) $shipping['value']);
        $this->assertSame('standard', $shipping['attributes'][ShippingConditionEnum::TIER->value]);
        $this->assertArrayNotHasKey(ShippingConditionEnum::CARRIER_AMOUNT->value, $shipping['attributes']);
        $this->assertArrayNotHasKey(ShippingConditionEnum::QUOTED_AMOUNT->value, $shipping['attributes']);
        $this->assertSame(100.0, $cart->getCondition(ShippingConditionEnum::NAME->value)->getAttributes()[ShippingConditionEnum::CARRIER_AMOUNT->value]);
    }

    public function testApplyingAnUnknownTierIsRefused(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(ApplyShippingTierToCartAction::UNAVAILABLE_MESSAGE);

        $this->applyTier($company, $this->cartWithOneItem(), 'express');
    }

    public function testApplyingATierReplacesThePreviousShippingCondition(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company, 'standard', 1));
        $this->createShippingTierOffer(
            $this->createShippingTier($company, 'express', 2),
            ['pricing_mode' => 'fixed', 'prices' => ['DOP' => 250]]
        );
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();

        $this->applyTier($company, $cart, 'standard');
        $this->applyTier($company, $cart, 'express');

        $this->assertCount(1, $cart->getConditions());
        $this->assertSame('express', $cart->getCondition(ShippingConditionEnum::NAME->value)->getAttributes()['shipping_tier']);
        $this->assertSame('+250', (string) $cart->getCondition(ShippingConditionEnum::NAME->value)->getValue());
    }

    public function testARequoteKeepsTheTierAndRefreshesThePrice(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), [
            'pricing_mode' => 'carrier_plus',
            'markup_percent' => 10,
        ]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        $this->applyTier($company, $cart, 'standard');

        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 120.0)];
        Cache::flush();
        new RequoteCartShippingAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
        )->execute();

        $condition = $cart->getCondition(ShippingConditionEnum::NAME->value);
        $this->assertSame('standard', $condition->getAttributes()[ShippingConditionEnum::TIER->value]);
        $this->assertSame('+132', (string) $condition->getValue());
        $this->assertSame(120.0, $condition->getAttributes()[ShippingConditionEnum::CARRIER_AMOUNT->value]);
    }

    public function testARequoteFallsBackToTheCheapestTierWhenTheChosenOneIsGone(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $standardOffer = $this->createShippingTierOffer($this->createShippingTier($company, 'standard', 1));
        $this->createShippingTierOffer(
            $this->createShippingTier($company, 'express', 2),
            ['pricing_mode' => 'fixed', 'prices' => ['DOP' => 250]]
        );
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        $this->applyTier($company, $cart, 'standard');
        $standardOffer->delete();

        new RequoteCartShippingAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
            fallBackToCheapest: true,
        )->execute();

        $this->assertSame(
            'express',
            $cart->getCondition(ShippingConditionEnum::NAME->value)->getAttributes()[ShippingConditionEnum::TIER->value]
        );
    }

    public function testARequoteWithoutFallbackRefusesWhenTheTierIsGone(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $offer = $this->createShippingTierOffer($this->createShippingTier($company));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        $this->applyTier($company, $cart, 'standard');
        $offer->delete();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(RequoteCartShippingAction::UNAVAILABLE_MESSAGE);

        new RequoteCartShippingAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
        )->execute();
    }

    public function testACompanyWithTiersRefusesCarrierQuotes(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(GetCartShippingQuotesAction::TIERS_ONLY_MESSAGE);

        $this->carrierQuotes($company, $this->cartWithOneItem());
    }

    public function testATierWithoutOffersKeepsCarrierQuotes(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTier($company);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $quotes = $this->carrierQuotes($company, $this->cartWithOneItem());

        $this->assertCount(1, $quotes);
        $this->assertSame(100.0, $quotes[0]->amount);
    }

    public function testCheckoutRefusesACarrierSelectionOnceTheCompanyShipsByTier(): void
    {
        $company = $this->companyWithCarrierIntegration();
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        new ApplyShippingQuoteToCartAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
            provider: 'fake-a',
            service: 'std',
            destination: new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();
        $this->createShippingTierOffer($this->createShippingTier($company));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(GetCartShippingQuotesAction::TIERS_ONLY_MESSAGE);

        new RequoteCartShippingAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
        )->execute();
    }

    public function testARequoteForTheCheckoutAddressRefusesATierThatDoesNotServeIt(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company), ['destinations' => ['country' => ['US']]]);
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        $this->applyTier($company, $cart, 'standard');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(RequoteCartShippingAction::UNAVAILABLE_MESSAGE);

        new RequoteCartShippingAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
            destination: new ShippingDestination(countryCode: 'do', city: 'Santo Domingo'),
        )->execute();
    }

    public function testATierCannotBeAppliedWithoutACity(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(ShippingDestination::CITY_REQUIRED_MESSAGE);

        new ApplyShippingTierToCartAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $this->cartWithOneItem(),
            tier: 'standard',
            destination: new ShippingDestination(countryCode: 'us'),
        )->execute();
    }

    public function testCheckoutRefusesAnAddressWithoutACity(): void
    {
        $company = $this->companyWithCarrierIntegration();
        $this->createShippingTierOffer($this->createShippingTier($company));
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        $cart = $this->cartWithOneItem();
        $this->applyTier($company, $cart, 'standard');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(ShippingDestination::CITY_REQUIRED_MESSAGE);

        new RequoteCartShippingAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
            destination: new ShippingDestination(countryCode: 'us'),
        )->execute();
    }

    private function carrierQuotes(Companies $company, Cart $cart): array
    {
        return new GetCartShippingQuotesAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            cart: $cart,
            destination: new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();
    }

    private function tierQuotes(Companies $company, ?Regions $region = null): array
    {
        $request = new ShipmentRequest(
            destinationCountry: Countries::where('code', 'us')->firstOrFail(),
            parcels: new DataCollection(Parcel::class, [new Parcel(weight: 1.0)]),
        );

        return new GetShippingTierQuotesAction(
            app: app(Apps::class),
            company: $company,
            region: $region ?? $this->region(),
            request: $request,
            destination: new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();
    }

    private function resolvedOfferId(Companies $company, string $country, int $regionId): ?int
    {
        $offers = new ResolveShippingTierOffersAction(
            app: app(Apps::class),
            company: $company,
            destination: new ShippingDestination(countryCode: $country),
            region: $this->region($regionId),
        )->execute();

        return $offers === [] ? null : $offers[0]->getId();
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

    private function region(int $id = 0): Regions
    {
        $region = new Regions();
        $region->id = $id;
        $region->setRelation('currency', new Currencies()->forceFill(['code' => 'DOP']));

        return $region;
    }
}
