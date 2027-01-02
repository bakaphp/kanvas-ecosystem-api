<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Tiers\Actions\PreviewShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOfferPreview;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPricing;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierPricingModeEnum;
use Tests\Souk\Concerns\CreatesShippingTiers;
use Tests\Souk\Support\FakeShippingRateProvider;
use Tests\TestCase;

final class PreviewShippingTierOfferActionTest extends TestCase
{
    use CreatesShippingTiers;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'ecosystem', 'commerce'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeShippingProviders(['fake-a', 'fake-b', 'fake-down']);
    }

    public function testAPositiveMarginIsTheCustomerPriceMinusTheCarrierCost(): void
    {
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $preview = $this->preview(
            ['fake-a:std'],
            new ShippingTierPricing(mode: ShippingTierPricingModeEnum::CARRIER_PLUS, markupPercent: 10),
        );

        $this->assertSame(110.0, $preview->choice->customerAmount);
        $this->assertSame(100.0, $preview->choice->quote->amount);
        $this->assertSame(10.0, $preview->margin());
        $this->assertSame('fake-a:std', $preview->chosenService());
        $this->assertSame('DOP', $preview->currency);
    }

    public function testANegativeMarginIsReportedNotBlocked(): void
    {
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $preview = $this->preview(
            ['fake-a:std'],
            new ShippingTierPricing(mode: ShippingTierPricingModeEnum::FIXED, fixedPrices: ['DOP' => 80.0]),
        );

        $this->assertSame(80.0, $preview->choice->customerAmount);
        $this->assertSame(-20.0, $preview->margin());
    }

    public function testEveryServiceShowsItsCarrierCostAndTheCheapestIsChosen(): void
    {
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];
        FakeShippingRateProvider::$quotes['fake-b'] = [$this->fakeCarrierQuote('fake-b', 'fast', 40.0)];

        $preview = $this->preview(['fake-a:std', 'fake-b:fast'], new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER));

        $this->assertSame(100.0, $preview->quotesByService['fake-a:std']->amount);
        $this->assertSame(40.0, $preview->quotesByService['fake-b:fast']->amount);
        $this->assertSame('fake-b:fast', $preview->chosenService());
        $this->assertSame(0.0, $preview->margin());
    }

    public function testAServiceWhoseProviderIsDownShowsNoCostAndTheOthersStillPreview(): void
    {
        FakeShippingRateProvider::$down = ['fake-down'];
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $preview = $this->preview(
            ['fake-a:std', 'fake-down:std'],
            new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER),
        );

        $this->assertNull($preview->quotesByService['fake-down:std']);
        $this->assertSame('fake-a:std', $preview->chosenService());
    }

    public function testWithNoAnsweringServiceThereIsNoChoiceAndNoMargin(): void
    {
        FakeShippingRateProvider::$down = ['fake-down'];

        $preview = $this->preview(['fake-down:std'], new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER));

        $this->assertNull($preview->choice);
        $this->assertNull($preview->chosenService());
        $this->assertNull($preview->margin());
    }

    public function testTheReferenceParcelIsQuotedOncePerProvider(): void
    {
        FakeShippingRateProvider::$quotes['fake-a'] = [
            $this->fakeCarrierQuote('fake-a', 'std', 100.0),
            $this->fakeCarrierQuote('fake-a', 'fast', 150.0),
        ];

        $this->preview(['fake-a:std', 'fake-a:fast'], new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER), 2.5);

        $this->assertSame(1, FakeShippingRateProvider::$calls['fake-a']);
        $this->assertArrayNotHasKey('fake-b', FakeShippingRateProvider::$calls);
    }

    public function testAMalformedServiceIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid service');

        $this->preview(['dhl'], new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER));
    }

    public function testAReferenceWeightOfZeroIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('reference_weight must be greater than zero');

        $this->preview(['fake-a:std'], new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER), 0.0);
    }

    public function testAnUnknownDestinationCountryIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown destination country');

        $this->preview(
            ['fake-a:std'],
            new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER),
            destination: new ShippingDestination(countryCode: 'zz-unknown'),
        );
    }

    public function testADestinationWithoutACityIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(ShippingDestination::CITY_REQUIRED_MESSAGE);

        $this->preview(
            ['fake-a:std'],
            new ShippingTierPricing(ShippingTierPricingModeEnum::CARRIER),
            destination: new ShippingDestination(countryCode: 'us', city: ' '),
        );
    }

    private function preview(
        array $services,
        ShippingTierPricing $pricing,
        float $referenceWeight = 1.0,
        ?ShippingDestination $destination = null,
    ): ShippingTierOfferPreview {
        $region = new Regions();
        $region->setRelation('currency', new Currencies()->forceFill(['code' => 'DOP']));

        return new PreviewShippingTierOfferAction(
            app: app(Apps::class),
            company: $this->companyWithCarrierIntegration(),
            region: $region,
            pricing: $pricing,
            services: $services,
            referenceWeight: $referenceWeight,
            destination: $destination ?? new ShippingDestination(countryCode: 'us', city: 'Miami'),
        )->execute();
    }
}
