<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Tiers\Actions\CreateShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\Actions\DeleteShippingTierAction;
use Kanvas\Souk\Shipping\Tiers\Actions\DeleteShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\Actions\SeedShippingTiersAction;
use Kanvas\Souk\Shipping\Tiers\Actions\UpdateShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferDestination;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\CreatesShippingTiers;
use Tests\Souk\Support\FakeShippingRateProvider;
use Tests\TestCase;

class ShippingTierCrudTest extends TestCase
{
    use CreatesShippingTiers;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'commerce', 'ecosystem', 'social', 'workflow'];

    private Apps $apps;

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->apps = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();

        Bouncer::scope()->to(RolesEnums::getScope($this->apps, global: true));
        Bouncer::assign('Admins')->to(auth()->user());
        Bouncer::allow('Admins')->to(['view', 'create', 'edit', 'delete'], ShippingTier::class);
        Bouncer::allow('Admins')->to(['view', 'create', 'edit', 'delete'], ShippingTierOffer::class);
        Bouncer::allow('Admins')->to('view-module-commerce');
    }

    public function testCreateStoresANormalizedTier(): void
    {
        $tier = $this->graphQLData(
            $this->createTier(['code' => ' Standard ', 'name' => ' Standard ', 'position' => 1]),
            'createShippingTier'
        );

        $this->assertSame('standard', $tier['code']);
        $this->assertSame('Standard', $tier['name']);
        $this->assertSame(1, $tier['position']);
        $this->assertTrue($tier['is_active']);
        $this->assertSame($this->company->getId(), (int) ShippingTier::findOrFail($tier['id'])->companies_id);
    }

    public function testUpdateChangesOnlyTheFieldsSent(): void
    {
        $tier = $this->graphQLData($this->createTier(['code' => 'express', 'name' => 'Express', 'position' => 2]), 'createShippingTier');

        $updated = $this->graphQLData(
            $this->graphQL('
                mutation($id: ID!, $input: UpdateShippingTierInput!) {
                    updateShippingTier(id: $id, input: $input) { id code name position is_active }
                }
            ', ['id' => $tier['id'], 'input' => ['is_active' => false]]),
            'updateShippingTier'
        );

        $this->assertFalse($updated['is_active']);
        $this->assertSame('express', $updated['code']);
        $this->assertSame(2, $updated['position']);
    }

    public function testListingReturnsOnlyTheCompanyTiers(): void
    {
        $this->createShippingTier($this->company, 'standard');
        $this->createShippingTier(Companies::factory()->create(), 'foreign-tier');

        $codes = collect($this->graphQL('query { shippingTiers(first: 100) { data { code } } }')
            ->json('data.shippingTiers.data'))->pluck('code')->all();

        $this->assertContains('standard', $codes);
        $this->assertNotContains('foreign-tier', $codes);
    }

    public function testDeletingATierSoftDeletesItsOffersAndTheirChildren(): void
    {
        $tier = $this->createShippingTier($this->company);
        $offer = $this->createShippingTierOffer($tier, ['pricing_mode' => 'fixed', 'prices' => ['DOP' => 100]]);
        $other = $this->createShippingTierOffer($tier, ['destinations' => ['country' => ['US']]]);

        $this->graphQL('mutation { deleteShippingTier(id: ' . $tier->getId() . ') }')
            ->assertJson(['data' => ['deleteShippingTier' => true]]);

        $this->assertSame(1, (int) ShippingTier::withTrashed()->findOrFail($tier->getId())->getRawOriginal('is_deleted'));
        $this->assertSame(1, (int) ShippingTierOffer::withTrashed()->findOrFail($offer->getId())->getRawOriginal('is_deleted'));
        $this->assertSame(
            1,
            (int) ShippingTierOfferPrice::withTrashed()->where('shipping_tier_offers_id', $offer->getId())->firstOrFail()->getRawOriginal('is_deleted')
        );
        $this->assertSame(
            1,
            (int) ShippingTierOfferDestination::withTrashed()->where('shipping_tier_offers_id', $other->getId())->firstOrFail()->getRawOriginal('is_deleted')
        );
    }

    public function testAnotherCompanysTierIsNeitherEditableNorDeletable(): void
    {
        $foreign = $this->createShippingTier(Companies::factory()->create(), 'foreign-tier');

        $update = $this->graphQL('
            mutation { updateShippingTier(id: ' . $foreign->getId() . ', input: {name: "Hijacked"}) { id } }
        ');
        $delete = $this->graphQL('mutation { deleteShippingTier(id: ' . $foreign->getId() . ') }');

        $this->assertNotNull($update->json('errors.0.message'));
        $this->assertNotNull($delete->json('errors.0.message'));
        $this->assertSame('Foreign-tier', ShippingTier::findOrFail($foreign->getId())->name);
    }

    public function testAnOfferCannotBeAttachedToAnotherCompanysTier(): void
    {
        $foreign = $this->createShippingTier(Companies::factory()->create(), 'foreign-tier');

        $response = $this->createOffer(['shipping_tier_id' => (string) $foreign->getId(), 'services' => ['dhl:P'], 'is_default' => true]);

        $this->assertNotNull($response->json('errors.0.message'));
        $this->assertSame(0, ShippingTierOffer::query()->where('shipping_tiers_id', $foreign->getId())->count());
    }

    public function testAnotherCompanysOfferIsNeitherListedNorEditable(): void
    {
        $foreignTier = $this->createShippingTier(Companies::factory()->create(), 'foreign-tier');
        $foreignOffer = $this->createShippingTierOffer($foreignTier);

        $listed = collect($this->graphQL('query { shippingTierOffers(first: 100) { data { id } } }')
            ->json('data.shippingTierOffers.data'))->pluck('id')->all();
        $update = $this->graphQL('
            mutation { updateShippingTierOffer(id: ' . $foreignOffer->getId() . ', input: {reference_weight: 9}) { id } }
        ');

        $this->assertNotContains((string) $foreignOffer->getId(), $listed);
        $this->assertNotNull($update->json('errors.0.message'));
        $this->assertSame('1.000', ShippingTierOffer::findOrFail($foreignOffer->getId())->reference_weight);
    }

    public function testTheShippingTierAbilitiesGateTheCrud(): void
    {
        Bouncer::disallow('Admins')->to('view', ShippingTier::class);
        Bouncer::refresh();

        $this->assertNotNull($this->graphQL('query { shippingTiers(first: 5) { data { id } } }')->json('errors.0.message'));
    }

    public function testTheOffersOfATierNeedTheOfferViewAbility(): void
    {
        $tier = $this->createShippingTier($this->company);
        $this->createShippingTierOffer($tier);
        Bouncer::disallow('Admins')->to('view', ShippingTierOffer::class);
        Bouncer::refresh();

        $withOffers = $this->graphQL('query { shippingTiers(first: 5) { data { id offers { pricing_mode markup_percent } } } }');
        $withoutOffers = $this->graphQL('query { shippingTiers(first: 5) { data { id } } }');

        $this->assertNotNull($withOffers->json('errors.0.message'));
        $this->assertNull($withOffers->json('data.shippingTiers.data.0.offers'));
        $this->assertContains((string) $tier->getId(), array_column($this->graphQLData($withoutOffers, 'shippingTiers')['data'], 'id'));
    }

    public function testCreateStoresAnOfferWithItsDestinationsAndServices(): void
    {
        $tier = $this->createShippingTier($this->company);

        $offer = $this->graphQLData($this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['DHL:P', 'dhl:P', 'INPOSDOM:ems'],
            'pricing_mode' => 'CARRIER_PLUS',
            'markup_percent' => 12.5,
            'markup_amount' => 3,
            'markup_currency' => 'dop',
            'reference_weight' => 2.5,
            'destinations' => [
                ['type' => 'COUNTRY', 'value' => 'us'],
                ['type' => 'COUNTRY', 'value' => 'do'],
            ],
        ]), 'createShippingTierOffer');

        $this->assertSame(['dhl:P', 'inposdom:ems'], $offer['services']);
        $this->assertSame('CARRIER_PLUS', $offer['pricing_mode']);
        $this->assertEquals(12.5, $offer['markup_percent']);
        $this->assertSame('DOP', $offer['markup_currency']);
        $this->assertEquals(2.5, $offer['reference_weight']);
        $this->assertFalse($offer['is_default']);
        $this->assertEqualsCanonicalizing(
            ['COUNTRY:US', 'COUNTRY:DO'],
            collect($offer['destinations'])->map(fn (array $row): string => $row['type'] . ':' . $row['value'])->all()
        );
        $this->assertSame((string) $tier->getId(), (string) $offer['tier']['id']);
    }

    public function testCreateStoresAFixedOfferWithOnePricePerCurrency(): void
    {
        $tier = $this->createShippingTier($this->company);

        $offer = $this->graphQLData($this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['dhl:P'],
            'pricing_mode' => 'FIXED',
            'prices' => [['currency' => 'dop', 'amount' => 350], ['currency' => 'USD', 'amount' => 6.5]],
            'is_default' => true,
        ]), 'createShippingTierOffer');

        $prices = collect($offer['prices'])->pluck('amount', 'currency');
        $this->assertEquals(350, $prices['DOP']);
        $this->assertEquals(6.5, $prices['USD']);
        $this->assertTrue($offer['is_default']);
        $this->assertSame([], $offer['destinations']);
    }

    public function testACarrierWithoutPricesOnlyTakesAFixedOffer(): void
    {
        $tier = $this->createShippingTier($this->company);

        $carrier = $this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['domex:7'],
            'pricing_mode' => 'CARRIER',
        ]);
        $fixed = $this->graphQLData($this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['domex:7'],
            'pricing_mode' => 'FIXED',
            'prices' => [['currency' => 'DOP', 'amount' => 300]],
            'is_default' => true,
        ]), 'createShippingTierOffer');

        $this->assertStringContainsString('use fixed pricing', (string) $carrier->json('errors.0.message'));
        $this->assertSame(['domex:7'], $fixed['services']);
    }

    public function testUpdateReplacesTheDestinationsAndPricesItIsGiven(): void
    {
        $tier = $this->createShippingTier($this->company);
        $offer = $this->createShippingTierOffer($tier, [
            'pricing_mode' => 'fixed',
            'prices' => ['DOP' => 100, 'USD' => 2],
            'destinations' => ['country' => ['US', 'DO']],
        ]);

        $updated = $this->graphQLData($this->updateOffer($offer->getId(), [
            'destinations' => [['type' => 'COUNTRY', 'value' => 'ES'], ['type' => 'COUNTRY', 'value' => 'DO']],
            'prices' => [['currency' => 'DOP', 'amount' => 120]],
        ]), 'updateShippingTierOffer');

        $this->assertEqualsCanonicalizing(['ES', 'DO'], collect($updated['destinations'])->pluck('value')->all());
        $this->assertSame(['DOP'], collect($updated['prices'])->pluck('currency')->all());
        $this->assertEquals(120, $updated['prices'][0]['amount']);
        $this->assertSame(
            1,
            ShippingTierOfferDestination::query()->where('shipping_tier_offers_id', $offer->getId())->where('value', 'DO')->count()
        );
    }

    public function testUpdateWithoutChildrenKeepsThem(): void
    {
        $tier = $this->createShippingTier($this->company);
        $offer = $this->createShippingTierOffer($tier, [
            'pricing_mode' => 'fixed',
            'prices' => ['DOP' => 100],
            'destinations' => ['country' => ['US']],
        ]);

        $updated = $this->graphQLData($this->updateOffer($offer->getId(), ['reference_weight' => 4]), 'updateShippingTierOffer');

        $this->assertEquals(4, $updated['reference_weight']);
        $this->assertCount(1, $updated['destinations']);
        $this->assertCount(1, $updated['prices']);
    }

    public function testUpdateCanSwitchThePricingModeAndClearTheMarkups(): void
    {
        $tier = $this->createShippingTier($this->company);
        $offer = $this->createShippingTierOffer($tier, [
            'pricing_mode' => 'carrier_plus',
            'markup_percent' => 10,
            'markup_amount' => 2,
            'markup_currency' => 'DOP',
        ]);

        $updated = $this->graphQLData($this->updateOffer($offer->getId(), [
            'pricing_mode' => 'CARRIER',
            'markup_percent' => null,
            'markup_amount' => null,
            'markup_currency' => null,
        ]), 'updateShippingTierOffer');

        $this->assertSame('CARRIER', $updated['pricing_mode']);
        $this->assertNull($updated['markup_percent']);
        $this->assertNull($updated['markup_amount']);
        $this->assertNull($updated['markup_currency']);
    }

    public function testADestinationAlreadyUsedByAnotherOfferOfTheTierIsRefused(): void
    {
        $tier = $this->createShippingTier($this->company);
        $this->createShippingTierOffer($tier, ['destinations' => ['country' => ['US']]]);

        $response = $this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['dhl:P'],
            'destinations' => [['type' => 'COUNTRY', 'value' => 'US']],
        ]);

        $this->assertStringContainsString('already belongs to another offer', (string) $response->json('errors.0.message'));
    }

    public function testTheSameDestinationCanBelongToOffersOfDifferentTiers(): void
    {
        $standard = $this->createShippingTier($this->company, 'standard', 1);
        $express = $this->createShippingTier($this->company, 'express', 2);
        $this->createShippingTierOffer($standard, ['destinations' => ['country' => ['US']]]);

        $response = $this->createOffer([
            'shipping_tier_id' => (string) $express->getId(),
            'services' => ['dhl:P'],
            'destinations' => [['type' => 'COUNTRY', 'value' => 'US']],
        ]);

        $this->graphQLData($response, 'createShippingTierOffer');
    }

    public function testATierCannotHaveTwoDefaultOffers(): void
    {
        $tier = $this->createShippingTier($this->company);
        $this->createShippingTierOffer($tier);

        $response = $this->createOffer(['shipping_tier_id' => (string) $tier->getId(), 'services' => ['dhl:P'], 'is_default' => true]);

        $this->assertStringContainsString('already has a default offer', (string) $response->json('errors.0.message'));
    }

    public function testARegionOfAnotherCompanyIsRejected(): void
    {
        $tier = $this->createShippingTier($this->company);
        $region = $this->persistedRegion(Companies::factory()->create());

        $response = $this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['dhl:P'],
            'destinations' => [['type' => 'REGION', 'value' => (string) $region->getId()]],
        ]);

        $this->assertStringContainsString('Unknown region ids', (string) $response->json('errors.0.message'));
    }

    public function testAFixedOfferNeedsAPriceInTheCurrencyOfItsRegions(): void
    {
        $tier = $this->createShippingTier($this->company);
        $region = $this->persistedRegion($this->company, 'DOP');

        $response = $this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['dhl:P'],
            'pricing_mode' => 'FIXED',
            'prices' => [['currency' => 'USD', 'amount' => 5]],
            'destinations' => [['type' => 'REGION', 'value' => (string) $region->getId()]],
        ]);

        $this->assertStringContainsString('add a fixed price in that currency', (string) $response->json('errors.0.message'));
    }

    public function testAnOfferOnARegionOfTheCompanyIsAccepted(): void
    {
        $tier = $this->createShippingTier($this->company);
        $region = $this->persistedRegion($this->company, 'DOP');

        $offer = $this->graphQLData($this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['dhl:P'],
            'pricing_mode' => 'FIXED',
            'prices' => [['currency' => 'DOP', 'amount' => 5]],
            'destinations' => [['type' => 'REGION', 'value' => (string) $region->getId()]],
        ]), 'createShippingTierOffer');

        $this->assertSame('REGION', $offer['destinations'][0]['type']);
    }

    #[DataProvider('invalidOffers')]
    public function testInvalidOffersAreRefusedWithAClearMessage(array $input, string $message): void
    {
        $tier = $this->createShippingTier($this->company);

        $response = $this->createOffer([
            'shipping_tier_id' => (string) $tier->getId(),
            'services' => ['dhl:P'],
            'is_default' => true,
            ...$input,
        ]);

        $this->assertStringContainsString($message, (string) $response->json('errors.0.message'));
        $this->assertSame(0, ShippingTierOffer::query()->where('shipping_tiers_id', $tier->getId())->count());
    }

    public static function invalidOffers(): array
    {
        return [
            'no services' => [['services' => []], 'services needs at least one'],
            'service without provider' => [['services' => ['P']], 'Invalid service'],
            'cheapest is not a tier service' => [['services' => ['cheapest']], 'Invalid service'],
            'another tier is not a carrier service' => [['services' => ['tier:express']], 'needs a carrier service'],
            'zero reference weight' => [['reference_weight' => 0], 'reference_weight must be greater than zero'],
            'reference weight stored as zero' => [['reference_weight' => 0.0001], 'reference_weight must be greater than zero'],
            'reference weight over the column' => [['reference_weight' => 100000], 'reference_weight must be greater than zero'],
            'carrier with a markup' => [['markup_percent' => 5], 'Markups do not apply to carrier'],
            'carrier with prices' => [['prices' => [['currency' => 'DOP', 'amount' => 1]]], 'Fixed prices do not apply'],
            'markup with more decimals than are stored' => [
                ['pricing_mode' => 'CARRIER_PLUS', 'markup_percent' => 10.1234],
                'markup_percent must be between',
            ],
            'carrier plus without markup' => [['pricing_mode' => 'CARRIER_PLUS'], 'needs markup_percent, markup_amount or both'],
            'carrier plus negative percent' => [
                ['pricing_mode' => 'CARRIER_PLUS', 'markup_percent' => -1],
                'markup_percent must be between',
            ],
            'markup amount without currency' => [
                ['pricing_mode' => 'CARRIER_PLUS', 'markup_amount' => 5],
                'needs a valid markup_currency',
            ],
            'markup currency without amount' => [
                ['pricing_mode' => 'CARRIER_PLUS', 'markup_percent' => 5, 'markup_currency' => 'DOP'],
                'markup_currency only applies with markup_amount',
            ],
            'fixed without prices' => [['pricing_mode' => 'FIXED'], 'fixed pricing needs at least one price'],
            'fixed negative price' => [
                ['pricing_mode' => 'FIXED', 'prices' => [['currency' => 'DOP', 'amount' => -1]]],
                'must be zero or more',
            ],
            'fixed duplicated currency' => [
                ['pricing_mode' => 'FIXED', 'prices' => [['currency' => 'DOP', 'amount' => 1], ['currency' => 'dop', 'amount' => 2]]],
                'Duplicated price for DOP',
            ],
            'fixed invalid currency' => [
                ['pricing_mode' => 'FIXED', 'prices' => [['currency' => 'PESO', 'amount' => 1]]],
                'valid currency code',
            ],
            'default with destinations' => [
                ['destinations' => [['type' => 'COUNTRY', 'value' => 'US']]],
                'default offer of a tier cannot have destinations',
            ],
            'not default without destinations' => [['is_default' => false], 'needs at least one destination'],
            'invalid country' => [
                ['is_default' => false, 'destinations' => [['type' => 'COUNTRY', 'value' => 'USA']]],
                'two-letter ISO country code',
            ],
            'duplicated destination' => [
                [
                    'is_default' => false,
                    'destinations' => [['type' => 'COUNTRY', 'value' => 'US'], ['type' => 'COUNTRY', 'value' => 'us']],
                ],
                'Duplicated destination country:US',
            ],
            'non numeric region' => [
                ['is_default' => false, 'destinations' => [['type' => 'REGION', 'value' => 'north']]],
                'numeric region id',
            ],
        ];
    }

    #[DataProvider('invalidTiers')]
    public function testInvalidTiersAreRefusedWithAClearMessage(array $input, string $message): void
    {
        $response = $this->createTier(['code' => 'standard', 'name' => 'Standard', ...$input]);

        $this->assertStringContainsString($message, (string) $response->json('errors.0.message'));
    }

    public static function invalidTiers(): array
    {
        return [
            'empty name' => [['name' => '  '], 'not to be null'],
            'long name' => [['name' => str_repeat('a', 256)], 'cannot be longer than 255'],
            'bad code' => [['code' => 'Fast Lane!'], 'lowercase letters'],
            'empty code' => [['code' => ''], 'not to be null'],
            'negative position' => [['position' => -1], 'position cannot be negative'],
        ];
    }

    public function testAnOfferIsRefusedWhenItsTierWasDeletedMeanwhile(): void
    {
        $tier = $this->createShippingTier($this->company);
        $data = ShippingTierOfferData::from(
            $this->apps,
            auth()->user(),
            $this->company,
            ['shipping_tier_id' => $tier->getId(), 'services' => ['dhl:P'], 'is_default' => true],
        );
        new DeleteShippingTierAction($tier)->execute();

        try {
            new CreateShippingTierOfferAction($data)->execute();
            $this->fail('The offer was created on a deleted tier');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('no longer exists', $exception->getMessage());
        }

        $this->assertSame(0, ShippingTierOffer::query()->where('shipping_tiers_id', $tier->getId())->count());
    }

    public function testAnOfferDeletedMeanwhileCannotBeUpdated(): void
    {
        $offer = $this->createShippingTierOffer($this->createShippingTier($this->company));
        $stale = ShippingTierOffer::query()->findOrFail($offer->getId());
        $data = ShippingTierOfferData::forUpdate(
            $stale,
            $this->apps,
            $this->company,
            auth()->user(),
            ['is_default' => false, 'destinations' => [['type' => 'country', 'value' => 'DO']]],
        );
        new DeleteShippingTierOfferAction($offer)->execute();

        try {
            new UpdateShippingTierOfferAction($stale, $data)->execute();
            $this->fail('A deleted offer was updated');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('no longer exists', $exception->getMessage());
        }

        $this->assertSame(
            0,
            ShippingTierOfferDestination::query()->where('shipping_tier_offers_id', $offer->getId())->count()
        );
    }

    public function testATierCodeIsUniquePerCompany(): void
    {
        $this->createShippingTier($this->company, 'standard');
        $this->createShippingTier(Companies::factory()->create(), 'express');

        $duplicate = $this->createTier(['code' => 'standard', 'name' => 'Again']);
        $sameCodeElsewhere = $this->createTier(['code' => 'express', 'name' => 'Express']);

        $this->assertStringContainsString('already exists', (string) $duplicate->json('errors.0.message'));
        $this->graphQLData($sameCodeElsewhere, 'createShippingTier');
    }

    public function testADeletedTierCodeCanBeReused(): void
    {
        $tier = $this->createShippingTier($this->company, 'standard');
        $tier->delete();

        $this->graphQLData($this->createTier(['code' => 'standard', 'name' => 'Standard']), 'createShippingTier');
    }

    public function testUpdateKeepingItsOwnCodeIsNotADuplicate(): void
    {
        $tier = $this->createShippingTier($this->company, 'standard');

        $updated = $this->graphQLData(
            $this->graphQL('
                mutation { updateShippingTier(id: ' . $tier->getId() . ', input: {code: "standard", name: "Renamed"}) { name } }
            '),
            'updateShippingTier'
        );

        $this->assertSame('Renamed', $updated['name']);
    }

    public function testSeedingCreatesStandardAndExpressOnceWithoutTouchingExistingOnes(): void
    {
        $company = Companies::factory()->create();
        $existing = $this->createShippingTier($company, 'standard', 7);

        $first = new SeedShippingTiersAction($this->apps, $company)->execute();
        $second = new SeedShippingTiersAction($this->apps, $company)->execute();

        $this->assertSame(['standard', 'express'], array_map(fn (ShippingTier $tier): string => $tier->code, $first));
        $this->assertSame($existing->getId(), $first[0]->getId());
        $this->assertSame(7, (int) ShippingTier::findOrFail($existing->getId())->position);
        $this->assertSame(2, ShippingTier::query()->where('companies_id', $company->getId())->count());
        $this->assertSame($first[1]->getId(), $second[1]->getId());
    }

    public function testThePreviewReturnsCarrierCostPriceAndMargin(): void
    {
        $this->fakeShippingProviders(['fake-a', 'fake-b', 'fake-down']);
        $this->linkCarrierIntegration($this->company);
        $region = $this->persistedRegion($this->company, 'DOP');
        FakeShippingRateProvider::$down = ['fake-down'];
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote(
            'fake-a',
            'std',
            100.0,
            transitMinDays: 2,
            transitMaxDays: 5,
        )];
        FakeShippingRateProvider::$quotes['fake-b'] = [$this->fakeCarrierQuote('fake-b', 'fast', 150.0)];

        $preview = $this->graphQLData($this->graphQL('
            query($input: ShippingTierOfferPreviewInput!) {
                shippingTierOfferPreview(input: $input) {
                    currency
                    chosen_service
                    carrier_amount
                    customer_amount
                    margin
                    services { service service_name carrier_amount transit_min_days transit_max_days chosen }
                }
            }
        ', ['input' => [
            'services' => ['fake-a:std', 'fake-b:fast', 'fake-down:std'],
            'pricing_mode' => 'CARRIER_PLUS',
            'markup_percent' => 10,
            'reference_weight' => 2,
            'destination' => ['country' => 'us'],
            'region_id' => (string) $region->getId(),
        ]]), 'shippingTierOfferPreview');

        $services = collect($preview['services'])->keyBy('service');
        $this->assertSame('DOP', $preview['currency']);
        $this->assertSame('fake-a:std', $preview['chosen_service']);
        $this->assertEquals(100, $preview['carrier_amount']);
        $this->assertEquals(110, $preview['customer_amount']);
        $this->assertEquals(10, $preview['margin']);
        $this->assertTrue($services['fake-a:std']['chosen']);
        $this->assertFalse($services['fake-b:fast']['chosen']);
        $this->assertEquals(150, $services['fake-b:fast']['carrier_amount']);
        $this->assertNull($services['fake-down:std']['carrier_amount']);
        $this->assertSame(5, $services['fake-a:std']['transit_max_days']);
    }

    public function testThePreviewReportsANegativeMarginForAFixedPriceBelowTheCarrierCost(): void
    {
        $this->fakeShippingProviders(['fake-a']);
        $this->linkCarrierIntegration($this->company);
        $region = $this->persistedRegion($this->company, 'DOP');
        FakeShippingRateProvider::$quotes['fake-a'] = [$this->fakeCarrierQuote('fake-a', 'std', 100.0)];

        $preview = $this->graphQLData($this->graphQL('
            query($input: ShippingTierOfferPreviewInput!) {
                shippingTierOfferPreview(input: $input) { customer_amount margin }
            }
        ', ['input' => [
            'services' => ['fake-a:std'],
            'pricing_mode' => 'FIXED',
            'prices' => [['currency' => 'DOP', 'amount' => 60]],
            'destination' => ['country' => 'us'],
            'region_id' => (string) $region->getId(),
        ]]), 'shippingTierOfferPreview');

        $this->assertEquals(60, $preview['customer_amount']);
        $this->assertEquals(-40, $preview['margin']);
    }

    public function testThePreviewNeedsTheViewAbility(): void
    {
        Bouncer::disallow('Admins')->to('view', ShippingTierOffer::class);
        Bouncer::refresh();

        $response = $this->graphQL('
            query($input: ShippingTierOfferPreviewInput!) {
                shippingTierOfferPreview(input: $input) { margin }
            }
        ', ['input' => ['services' => ['fake-a:std'], 'destination' => ['country' => 'us']]]);

        $this->assertNotNull($response->json('errors.0.message'));
    }

    private function createTier(array $input): TestResponse
    {
        return $this->graphQL('
            mutation($input: ShippingTierInput!) {
                createShippingTier(input: $input) { id code name position is_active }
            }
        ', ['input' => $input]);
    }

    private function createOffer(array $input): TestResponse
    {
        return $this->graphQL('
            mutation($input: ShippingTierOfferInput!) {
                createShippingTierOffer(input: $input) { ' . $this->offerFields() . ' }
            }
        ', ['input' => $input]);
    }

    private function updateOffer(int $id, array $input): TestResponse
    {
        return $this->graphQL('
            mutation($id: ID!, $input: UpdateShippingTierOfferInput!) {
                updateShippingTierOffer(id: $id, input: $input) { ' . $this->offerFields() . ' }
            }
        ', ['id' => $id, 'input' => $input]);
    }

    private function offerFields(): string
    {
        return '
            id
            services
            pricing_mode
            markup_percent
            markup_amount
            markup_currency
            reference_weight
            is_default
            tier { id }
            destinations { type value }
            prices { currency amount }
        ';
    }
}
