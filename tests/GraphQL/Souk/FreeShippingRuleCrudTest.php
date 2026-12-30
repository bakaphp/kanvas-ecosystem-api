<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\FreeShipping\Actions\CreateFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\UpdateFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRule as FreeShippingRuleData;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRuleCondition;
use Kanvas\Souk\Shipping\FreeShipping\Repositories\FreeShippingRulesRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\BuildsShippingCart;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\TestCase;

class FreeShippingRuleCrudTest extends TestCase
{
    use BuildsShippingCart;
    use CreatesFreeShippingRules;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'commerce', 'ecosystem', 'social'];

    private Apps $apps;

    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->apps = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();

        Bouncer::scope()->to(RolesEnums::getScope($this->apps, global: true));
        Bouncer::assign('Admins')->to(auth()->user());
        Bouncer::allow('Admins')->to(['view', 'create', 'edit', 'delete'], FreeShippingRule::class);
        Bouncer::allow('Admins')->to('view-module-commerce');
    }

    public function testCreateStoresTheRuleItsConditionsAndResolvesTheTargets(): void
    {
        $variant = $this->variantOfProduct(null);
        $productId = (int) $variant->products_id;
        $categoryId = $this->categorize($variant);
        $tagId = $this->tag($variant);
        $region = $this->regionOf($this->company);

        $response = $this->createRule([
            'name' => 'Spring',
            'mixed_cart' => 'PRORATED',
            'services' => ['cheapest', 'DHL:N'],
            'starts_at' => '2026-01-01 00:00:00',
            'ends_at' => '2030-01-01 00:00:00',
            'conditions' => [
                ['type' => 'PRODUCT', 'value' => (string) $productId],
                ['type' => 'CATEGORY', 'value' => (string) $categoryId],
                ['type' => 'COLLECTION', 'value' => (string) $tagId],
                ['type' => 'REGION', 'value' => (string) $region->getId()],
                ['type' => 'COUNTRY', 'value' => 'us'],
                ['type' => 'MIN_SUBTOTAL', 'amount' => 100, 'currency' => 'usd'],
            ],
        ]);

        $rule = $this->graphQLData($response, 'createFreeShippingRule');
        $conditions = collect($rule['conditions'])->keyBy('type');

        $this->assertSame('Spring', $rule['name']);
        $this->assertTrue($rule['is_active']);
        $this->assertSame('PRORATED', $rule['mixed_cart']);
        $this->assertSame(['cheapest', 'dhl:N'], $rule['services']);
        $this->assertCount(6, $conditions);
        $this->assertSame('IN', $conditions['PRODUCT']['operator']);
        $this->assertSame($productId, (int) $conditions['PRODUCT']['target']['id']);
        $this->assertSame((string) Products::findOrFail($productId)->name, $conditions['PRODUCT']['target']['name']);
        $this->assertTrue($conditions['PRODUCT']['target']['exists']);
        $this->assertTrue($conditions['CATEGORY']['target']['exists']);
        $this->assertTrue($conditions['COLLECTION']['target']['exists']);
        $this->assertSame($region->name, $conditions['REGION']['target']['name']);
        $this->assertSame('US', $conditions['COUNTRY']['value']);
        $this->assertNull($conditions['COUNTRY']['target']);
        $this->assertNull($conditions['MIN_SUBTOTAL']['target']);
        $this->assertEquals(100.0, $conditions['MIN_SUBTOTAL']['amount']);
        $this->assertSame('USD', $conditions['MIN_SUBTOTAL']['currency']);
        $this->assertSame($this->company->getId(), (int) FreeShippingRule::findOrFail($rule['id'])->companies_id);
    }

    public function testACreatedRuleFeedsTheEvaluation(): void
    {
        $this->createRule(['name' => 'Evaluated', 'conditions' => [['type' => 'COUNTRY', 'value' => 'DO']]])
            ->assertSuccessful();

        $rules = FreeShippingRulesRepository::forCompany($this->apps, $this->company);

        $this->assertSame('Evaluated', $rules[0]->name);
        $this->assertSame(['DO'], $rules[0]->countries);
    }

    public function testATargetThatWasDeletedShowsAsMissing(): void
    {
        $variant = $this->variantOfProduct(null);
        $rule = $this->graphQLData(
            $this->createRule([
                'name' => 'Gone',
                'conditions' => [['type' => 'PRODUCT', 'value' => (string) $variant->products_id]],
            ]),
            'createFreeShippingRule'
        );
        DB::connection('inventory')->table('products')->where('id', $variant->products_id)->update(['is_deleted' => 1]);

        $listed = $this->listRules()->json('data.freeShippingRules.data');
        $target = collect($listed)->firstWhere('id', $rule['id'])['conditions'][0]['target'];

        $this->assertFalse($target['exists']);
        $this->assertNull($target['name']);
        $this->assertSame((int) $variant->products_id, (int) $target['id']);

        DB::connection('inventory')->table('products')->where('id', $variant->products_id)->update(['is_deleted' => 0]);
    }

    public function testUpdateReplacesTheConditionSetItIsGiven(): void
    {
        $rule = $this->graphQLData($this->createRule([
            'name' => 'Replace',
            'conditions' => [
                ['type' => 'COUNTRY', 'value' => 'US'],
                ['type' => 'COUNTRY', 'value' => 'DO'],
                ['type' => 'MIN_SUBTOTAL', 'amount' => 50, 'currency' => 'USD'],
            ],
        ]), 'createFreeShippingRule');

        $updated = $this->graphQLData($this->updateRule($rule['id'], [
            'name' => 'Replaced',
            'conditions' => [
                ['type' => 'COUNTRY', 'value' => 'US'],
                ['type' => 'MIN_SUBTOTAL', 'amount' => 80, 'currency' => 'USD'],
                ['type' => 'COUNTRY', 'value' => 'ES'],
            ],
        ]), 'updateFreeShippingRule');

        $values = collect($updated['conditions'])
            ->map(fn (array $row): string => $row['type'] . ':' . ($row['value'] ?? $row['amount']));
        $this->assertSame('Replaced', $updated['name']);
        $this->assertEqualsCanonicalizing(['COUNTRY:US', 'COUNTRY:ES', 'MIN_SUBTOTAL:80'], $values->all());
        $this->assertSame(
            1,
            FreeShippingRuleCondition::withTrashed()
                ->where('free_shipping_rules_id', $rule['id'])
                ->where('is_deleted', 1)
                ->count()
        );
    }

    public function testAConditionRemovedAndAddedAgainIsRestored(): void
    {
        $rule = $this->graphQLData($this->createRule([
            'name' => 'Restore',
            'conditions' => [['type' => 'COUNTRY', 'value' => 'US']],
        ]), 'createFreeShippingRule');
        $this->updateRule($rule['id'], ['conditions' => []])->assertSuccessful();

        $restored = $this->graphQLData($this->updateRule($rule['id'], [
            'conditions' => [['type' => 'COUNTRY', 'value' => 'US']],
        ]), 'updateFreeShippingRule');

        $this->assertCount(1, $restored['conditions']);
        $this->assertSame(
            1,
            FreeShippingRuleCondition::withTrashed()->where('free_shipping_rules_id', $rule['id'])->count()
        );
    }

    public function testUpdateWithoutConditionsKeepsThem(): void
    {
        $rule = $this->graphQLData($this->createRule([
            'name' => 'Keep',
            'conditions' => [['type' => 'COUNTRY', 'value' => 'US']],
        ]), 'createFreeShippingRule');

        $updated = $this->graphQLData($this->updateRule($rule['id'], [
            'is_active' => false,
            'ends_at' => '2031-01-01 00:00:00',
        ]), 'updateFreeShippingRule');

        $this->assertFalse($updated['is_active']);
        $this->assertCount(1, $updated['conditions']);
        $this->assertSame([], FreeShippingRulesRepository::forCompany($this->apps, $this->company));
    }

    public function testAnUpdateReachesTheEvaluationThroughTheCache(): void
    {
        $rule = $this->graphQLData($this->createRule([
            'name' => 'Cached',
            'conditions' => [['type' => 'COUNTRY', 'value' => 'US']],
        ]), 'createFreeShippingRule');
        $this->assertSame(['US'], FreeShippingRulesRepository::forCompany($this->apps, $this->company)[0]->countries);

        $this->updateRule($rule['id'], ['conditions' => [['type' => 'COUNTRY', 'value' => 'DO']]])->assertSuccessful();

        $this->assertSame(['DO'], FreeShippingRulesRepository::forCompany($this->apps, $this->company)[0]->countries);
    }

    public function testDeleteSoftDeletesTheRuleAndItsConditions(): void
    {
        $rule = $this->graphQLData($this->createRule([
            'name' => 'Remove',
            'conditions' => [['type' => 'COUNTRY', 'value' => 'US'], ['type' => 'COUNTRY', 'value' => 'DO']],
        ]), 'createFreeShippingRule');
        $this->assertCount(1, FreeShippingRulesRepository::forCompany($this->apps, $this->company));

        $this->graphQL('mutation { deleteFreeShippingRule(id: ' . $rule['id'] . ') }')
            ->assertJson(['data' => ['deleteFreeShippingRule' => true]]);

        $deletedRule = FreeShippingRule::withTrashed()->findOrFail($rule['id']);
        $this->assertSame(1, (int) $deletedRule->getRawOriginal('is_deleted'));
        $this->assertSame(
            2,
            FreeShippingRuleCondition::withTrashed()
                ->where('free_shipping_rules_id', $rule['id'])
                ->where('is_deleted', 1)
                ->count()
        );
        $this->assertSame([], FreeShippingRulesRepository::forCompany($this->apps, $this->company));
        $ids = collect($this->listRules()->json('data.freeShippingRules.data'))->pluck('id')->all();
        $this->assertNotContains($rule['id'], $ids);
    }

    public function testAnotherCompanysRulesAreNeitherListedNorEditable(): void
    {
        $other = Companies::factory()->create();
        $foreign = $this->createFreeShippingRule($other, ['countries' => ['US']], ['name' => 'Foreign']);
        $own = $this->graphQLData($this->createRule(['name' => 'Own']), 'createFreeShippingRule');

        $names = collect($this->listRules()->json('data.freeShippingRules.data'))->pluck('name')->all();
        $update = $this->updateRule((string) $foreign->getId(), ['name' => 'Hijacked']);
        $delete = $this->graphQL('mutation { deleteFreeShippingRule(id: ' . $foreign->getId() . ') }');

        $this->assertContains('Own', $names);
        $this->assertNotContains('Foreign', $names);
        $this->assertNotNull($update->json('errors.0.message'));
        $this->assertNotNull($delete->json('errors.0.message'));
        $this->assertSame('Foreign', FreeShippingRule::findOrFail($foreign->getId())->name);
        $this->assertNotNull($own['id']);
    }

    public function testARegionOfAnotherCompanyIsRejected(): void
    {
        $region = $this->regionOf(Companies::factory()->create());

        $response = $this->createRule([
            'name' => 'Foreign region',
            'conditions' => [['type' => 'REGION', 'value' => (string) $region->getId()]],
        ]);

        $this->assertStringContainsString('Unknown region ids', $response->json('errors.0.message'));
    }

    public function testATargetOfAnotherCompanyShowsAsMissing(): void
    {
        $foreignRegion = $this->regionOf(Companies::factory()->create());
        $ownRegion = $this->regionOf($this->company);
        $rule = $this->createFreeShippingRule(
            $this->company,
            ['regions' => [$foreignRegion->getId(), $ownRegion->getId()]]
        );

        $listed = collect($this->listRules()->json('data.freeShippingRules.data'))
            ->firstWhere('id', (string) $rule->getId());
        $targets = collect($listed['conditions'])
            ->keyBy(fn (array $condition): int => (int) $condition['value'])
            ->map(fn (array $condition): array => $condition['target']);

        $this->assertFalse($targets[$foreignRegion->getId()]['exists']);
        $this->assertNull($targets[$foreignRegion->getId()]['name']);
        $this->assertTrue($targets[$ownRegion->getId()]['exists']);
        $this->assertSame($ownRegion->name, $targets[$ownRegion->getId()]['name']);
    }

    public function testCreateStoresAnItemPriceAndASubtotalRange(): void
    {
        $response = $this->createRule([
            'name' => 'Range',
            'conditions' => [
                ['type' => 'MIN_ITEM_PRICE', 'amount' => 25.5, 'currency' => 'usd'],
                ['type' => 'MIN_SUBTOTAL', 'amount' => 50, 'currency' => 'USD'],
                ['type' => 'MAX_SUBTOTAL', 'amount' => 200, 'currency' => 'usd'],
                ['type' => 'MAX_SUBTOTAL', 'amount' => 90000, 'currency' => 'dop'],
            ],
        ]);

        $rule = $this->graphQLData($response, 'createFreeShippingRule');
        $conditions = collect($rule['conditions']);
        $evaluated = FreeShippingRulesRepository::forCompany($this->apps, $this->company)[0];

        $this->assertCount(4, $conditions);
        $this->assertSame('MIN_ITEM_PRICE', $conditions->firstWhere('type', 'MIN_ITEM_PRICE')['type']);
        $this->assertNull($conditions->firstWhere('type', 'MAX_SUBTOTAL')['target']);
        $this->assertSame(['USD' => 25.5], $evaluated->minItemPrice);
        $this->assertSame(['USD' => 50.0], $evaluated->minSubtotal);
        $this->assertEquals(['USD' => 200.0, 'DOP' => 90000.0], $evaluated->maxSubtotal);
    }

    public function testAnAmountOfAThreeDecimalCurrencyIsStoredWithoutLoss(): void
    {
        $response = $this->createRule([
            'name' => 'Kuwait',
            'conditions' => [['type' => 'MIN_SUBTOTAL', 'amount' => 100.001, 'currency' => 'kwd']],
        ]);

        $rule = $this->graphQLData($response, 'createFreeShippingRule');
        $stored = FreeShippingRuleCondition::query()->where('free_shipping_rules_id', $rule['id'])->firstOrFail();

        $this->assertEquals(100.001, $rule['conditions'][0]['amount']);
        $this->assertSame('100.001', $stored->amount);
        $this->assertSame(100.001, FreeShippingRulesRepository::forCompany($this->apps, $this->company)[0]->minSubtotalFor('KWD'));
    }

    public function testNumericIdsAreStoredWithoutLeadingZeros(): void
    {
        $variant = $this->variantOfProduct(null);
        $productId = (int) $variant->products_id;

        $response = $this->createRule([
            'name' => 'Padded',
            'conditions' => [['type' => 'PRODUCT', 'value' => '000' . $productId]],
        ]);

        $rule = $this->graphQLData($response, 'createFreeShippingRule');
        $this->assertSame((string) $productId, $rule['conditions'][0]['value']);
        $this->assertSame([$productId], FreeShippingRulesRepository::forCompany($this->apps, $this->company)[0]->products);
    }

    public function testTwoUpdatesFromTheSameStaleRuleCannotLeaveAReversedWindow(): void
    {
        $created = $this->graphQLData($this->createRule([
            'name' => 'Window',
            'starts_at' => '2027-01-01 00:00:00',
            'ends_at' => '2027-01-10 00:00:00',
        ]), 'createFreeShippingRule');
        $first = FreeShippingRule::findOrFail($created['id']);
        $second = FreeShippingRule::findOrFail($created['id']);
        $user = auth()->user();
        $firstData = FreeShippingRuleData::forUpdate($first, $this->apps, $this->company, $user, [
            'starts_at' => '2027-01-08 00:00:00',
        ]);
        $secondData = FreeShippingRuleData::forUpdate($second, $this->apps, $this->company, $user, [
            'ends_at' => '2027-01-05 00:00:00',
        ]);

        new UpdateFreeShippingRuleAction($first, $firstData)->execute();

        $this->expectException(ValidationException::class);

        try {
            new UpdateFreeShippingRuleAction($second, $secondData)->execute();
        } finally {
            $stored = FreeShippingRule::findOrFail($created['id']);
            $this->assertSame('2027-01-08', $stored->starts_at->toDateString());
            $this->assertSame('2027-01-10', $stored->ends_at->toDateString());
        }
    }

    public function testAnUpdateKeepsTheFieldsItDidNotSendFromTheLockedRow(): void
    {
        $created = $this->graphQLData($this->createRule(['name' => 'Fields']), 'createFreeShippingRule');
        $stale = FreeShippingRule::findOrFail($created['id']);
        $data = FreeShippingRuleData::forUpdate($stale, $this->apps, $this->company, auth()->user(), [
            'is_active' => false,
        ]);
        FreeShippingRule::query()->whereKey($created['id'])->update(['name' => 'Renamed elsewhere']);

        new UpdateFreeShippingRuleAction($stale, $data)->execute();

        $stored = FreeShippingRule::findOrFail($created['id']);
        $this->assertSame('Renamed elsewhere', $stored->name);
        $this->assertFalse($stored->is_active);
    }

    public function testTheWindowIsReadAndShownInTheCompanyTimezone(): void
    {
        $this->company->timezone = 'America/Santo_Domingo';
        $this->company->saveQuietly();

        $created = $this->graphQLData($this->createRule([
            'name' => 'Local window',
            'starts_at' => '2027-01-01 00:00:00',
            'ends_at' => '2027-01-31 23:59:00',
        ]), 'createFreeShippingRule');
        $stored = FreeShippingRule::findOrFail($created['id']);

        $this->assertSame('2027-01-01 00:00:00', $created['starts_at']);
        $this->assertSame('2027-01-31 23:59:00', $created['ends_at']);
        $this->assertSame('2027-01-01 04:00:00', $stored->starts_at->utc()->toDateTimeString());
        $this->assertSame('2027-02-01 03:59:00', $stored->ends_at->utc()->toDateTimeString());

        try {
            Carbon::setTestNow('2027-02-01 02:00:00');
            $this->assertCount(1, FreeShippingRulesRepository::forCompany($this->apps, $this->company));

            Carbon::setTestNow('2027-02-01 04:30:00');
            $this->assertCount(0, FreeShippingRulesRepository::forCompany($this->apps, $this->company));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testAnUpdatedEndIsReadInTheCompanyTimezone(): void
    {
        $this->company->timezone = 'America/Santo_Domingo';
        $this->company->saveQuietly();
        $created = $this->graphQLData($this->createRule(['name' => 'Moved end']), 'createFreeShippingRule');

        $updated = $this->graphQLData(
            $this->updateRule($created['id'], ['ends_at' => '2027-03-15 18:30:00']),
            'updateFreeShippingRule'
        );

        $this->assertSame('2027-03-15 18:30:00', $updated['ends_at']);
        $this->assertSame(
            '2027-03-15 22:30:00',
            FreeShippingRule::findOrFail($created['id'])->ends_at->utc()->toDateTimeString()
        );
    }

    public function testAServiceKeepsTheCatalogCaseAndStillMatchesTheQuote(): void
    {
        $created = $this->graphQLData(
            $this->createRule(['name' => 'Express', 'services' => ['dhl:P', 'DHL:p', 'Cheapest', 'inposdom:ems']]),
            'createFreeShippingRule'
        );

        $rule = FreeShippingRulesRepository::forCompany($this->apps, $this->company)[0];

        $this->assertSame(['dhl:P', 'cheapest', 'inposdom:ems'], $created['services']);
        $this->assertTrue($rule->coversService('dhl', 'P'));
        $this->assertTrue($rule->coversService('INPOSDOM', 'EMS'));
        $this->assertTrue($rule->wantsCheapestOnly());
    }

    public function testTheNotInOperatorIsRefusedOnSave(): void
    {
        $data = FreeShippingRuleData::from(
            $this->apps,
            auth()->user(),
            $this->company,
            ['name' => 'Not in', 'conditions' => [['type' => 'country', 'operator' => 'not_in', 'value' => 'US']]]
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not_in operator is not supported');

        new CreateFreeShippingRuleAction($data)->execute();
    }

    public function testListingNeedsTheViewAbility(): void
    {
        Bouncer::disallow('Admins')->to('view', FreeShippingRule::class);
        Bouncer::refresh();

        $this->assertNotNull($this->listRules()->json('errors.0.message'));
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputIsRefusedWithAClearMessage(array $input, string $message): void
    {
        $response = $this->createRule(['name' => 'Invalid', ...$input]);

        $this->assertStringContainsString($message, (string) $response->json('errors.0.message'));
        $this->assertSame(
            0,
            FreeShippingRule::query()->where('companies_id', $this->company->getId())->where('name', 'Invalid')->count()
        );
    }

    public static function invalidInputs(): array
    {
        return [
            'unknown product' => [
                ['conditions' => [['type' => 'PRODUCT', 'value' => '999999999']]],
                'Unknown product ids',
            ],
            'unknown category' => [
                ['conditions' => [['type' => 'CATEGORY', 'value' => '999999999']]],
                'Unknown category ids',
            ],
            'unknown collection' => [
                ['conditions' => [['type' => 'COLLECTION', 'value' => '999999999']]],
                'Unknown collection ids',
            ],
            'unknown region' => [
                ['conditions' => [['type' => 'REGION', 'value' => '999999999']]],
                'Unknown region ids',
            ],
            'non numeric product' => [
                ['conditions' => [['type' => 'PRODUCT', 'value' => 'abc']]],
                'needs a numeric id',
            ],
            'bad country' => [
                ['conditions' => [['type' => 'COUNTRY', 'value' => 'USA']]],
                'two-letter ISO country code',
            ],
            'bad currency' => [
                ['conditions' => [['type' => 'MIN_SUBTOTAL', 'amount' => 10, 'currency' => 'US1']]],
                'valid currency code',
            ],
            'negative amount' => [
                ['conditions' => [['type' => 'MIN_SUBTOTAL', 'amount' => -1, 'currency' => 'USD']]],
                'amount of zero or more',
            ],
            'missing amount' => [
                ['conditions' => [['type' => 'MIN_SUBTOTAL', 'currency' => 'USD']]],
                'amount of zero or more',
            ],
            'two minimums for a currency' => [
                ['conditions' => [
                    ['type' => 'MIN_SUBTOTAL', 'amount' => 10, 'currency' => 'USD'],
                    ['type' => 'MIN_SUBTOTAL', 'amount' => 20, 'currency' => 'usd'],
                ]],
                'Duplicated min_subtotal condition',
            ],
            'minimum above the maximum' => [
                ['conditions' => [
                    ['type' => 'MIN_SUBTOTAL', 'amount' => 200, 'currency' => 'USD'],
                    ['type' => 'MAX_SUBTOTAL', 'amount' => 100, 'currency' => 'USD'],
                ]],
                'min_subtotal cannot be greater than max_subtotal for USD',
            ],
            'two maximums for a currency' => [
                ['conditions' => [
                    ['type' => 'MAX_SUBTOTAL', 'amount' => 10, 'currency' => 'USD'],
                    ['type' => 'MAX_SUBTOTAL', 'amount' => 20, 'currency' => 'usd'],
                ]],
                'Duplicated max_subtotal condition',
            ],
            'two item prices for a currency' => [
                ['conditions' => [
                    ['type' => 'MIN_ITEM_PRICE', 'amount' => 10, 'currency' => 'USD'],
                    ['type' => 'MIN_ITEM_PRICE', 'amount' => 20, 'currency' => 'usd'],
                ]],
                'Duplicated min_item_price condition',
            ],
            'bad maximum currency' => [
                ['conditions' => [['type' => 'MAX_SUBTOTAL', 'amount' => 10, 'currency' => 'US1']]],
                'A max_subtotal condition needs a valid currency code',
            ],
            'negative maximum' => [
                ['conditions' => [['type' => 'MAX_SUBTOTAL', 'amount' => -1, 'currency' => 'USD']]],
                'A max_subtotal condition needs an amount of zero or more',
            ],
            'bad item price currency' => [
                ['conditions' => [['type' => 'MIN_ITEM_PRICE', 'amount' => 10, 'currency' => 'XX']]],
                'A min_item_price condition needs a valid currency code',
            ],
            'negative item price' => [
                ['conditions' => [['type' => 'MIN_ITEM_PRICE', 'amount' => -5, 'currency' => 'USD']]],
                'A min_item_price condition needs an amount of zero or more',
            ],
            'value on an item price' => [
                ['conditions' => [['type' => 'MIN_ITEM_PRICE', 'value' => '5', 'amount' => 5, 'currency' => 'USD']]],
                'takes amount and currency, not value',
            ],
            'amount on a country' => [
                ['conditions' => [['type' => 'COUNTRY', 'value' => 'US', 'amount' => 5]]],
                'only apply to min_subtotal',
            ],
            'duplicated country' => [
                ['conditions' => [['type' => 'COUNTRY', 'value' => 'US'], ['type' => 'COUNTRY', 'value' => 'us']]],
                'Duplicated country condition',
            ],
            'bad service' => [
                ['services' => ['dhl']],
                'Invalid service',
            ],
            'no service' => [
                ['services' => []],
                'needs at least one entry',
            ],
            'window reversed' => [
                ['starts_at' => '2030-01-01 00:00:00', 'ends_at' => '2029-01-01 00:00:00'],
                'starts_at must be before ends_at',
            ],
            'blank name' => [
                ['name' => '   '],
                'input.name',
            ],
            'name over the column size' => [
                ['name' => str_repeat('a', 256)],
                'cannot be longer than 255',
            ],
            'amount over the column size' => [
                ['conditions' => [['type' => 'MAX_SUBTOTAL', 'amount' => 10000000000000, 'currency' => 'USD']]],
                'cannot exceed',
            ],
            'amount with four decimals' => [
                ['conditions' => [['type' => 'MIN_SUBTOTAL', 'amount' => 10.0001, 'currency' => 'USD']]],
                'more than 3 decimals',
            ],
            'id over the integer range' => [
                ['conditions' => [['type' => 'PRODUCT', 'value' => '99999999999999999999']]],
                'needs a numeric id as value',
            ],
            'id longer than the value column' => [
                ['conditions' => [['type' => 'PRODUCT', 'value' => str_repeat('9', 80)]]],
                'needs a numeric id as value',
            ],
        ];
    }

    private function regionOf(Companies $company): Regions
    {
        return Regions::create([
            'apps_id' => $this->apps->getId(),
            'companies_id' => $company->getId(),
            'users_id' => 0,
            'name' => 'Region ' . uniqid(),
            'is_default' => 0,
            'is_deleted' => 0,
        ]);
    }

    private function createRule(array $input): TestResponse
    {
        return $this->graphQL('
            mutation($input: FreeShippingRuleInput!) {
                createFreeShippingRule(input: $input) {
                    ' . $this->ruleFields() . '
                }
            }
        ', ['input' => $input]);
    }

    private function updateRule(string $id, array $input): TestResponse
    {
        return $this->graphQL('
            mutation($id: ID!, $input: UpdateFreeShippingRuleInput!) {
                updateFreeShippingRule(id: $id, input: $input) {
                    ' . $this->ruleFields() . '
                }
            }
        ', ['id' => $id, 'input' => $input]);
    }

    private function listRules(): TestResponse
    {
        return $this->graphQL('
            query {
                freeShippingRules(first: 100) {
                    data {
                        ' . $this->ruleFields() . '
                    }
                }
            }
        ');
    }

    private function ruleFields(): string
    {
        return 'id name is_active mixed_cart services starts_at ends_at
            conditions { id type operator value amount currency target { id name exists } }';
    }
}
