<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRuleEvaluator;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingMixedCartEnum;
use Kanvas\Souk\Shipping\FreeShipping\Repositories\FreeShippingRulesRepository;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\TestCase;

final class FreeShippingRuleTest extends TestCase
{
    use CreatesFreeShippingRules;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce', 'ecosystem'];

    public function testACompanyWithoutRulesHasNone(): void
    {
        $this->assertSame([], $this->rulesOf(Companies::factory()->create()));
    }

    public function testARuleIsHydratedFromItsRowsWithDefaults(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, ['min_subtotal' => ['usd' => 100]]);

        $rule = $this->rulesOf($company)[0];

        $this->assertSame(100.0, $rule->minSubtotalFor('USD'));
        $this->assertSame([], $rule->countries);
        $this->assertTrue($rule->wantsCheapestOnly());
        $this->assertSame(FreeShippingMixedCartEnum::ALL_OR_NOTHING, $rule->mixedCart);
        $this->assertNotNull($rule->id);
        $this->assertNotNull($rule->name);
    }

    public function testEveryConditionTypeIsHydrated(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, [
            'min_subtotal' => ['USD' => 100, 'DOP' => 6000],
            'countries' => ['do', 'US'],
            'regions' => [3],
            'products' => [10, 11],
            'categories' => [4],
            'collections' => [7, 8],
            'services' => ['cheapest', 'DHL:N'],
            'mixed_cart' => 'prorated',
        ]);

        $rule = $this->rulesOf($company)[0];

        $this->assertSame(6000.0, $rule->minSubtotalFor('DOP'));
        $this->assertTrue($rule->coversCountry('us'));
        $this->assertTrue($rule->coversCountry(' DO '));
        $this->assertFalse($rule->coversCountry('ES'));
        $this->assertTrue($rule->coversService('dhl', 'n'));
        $this->assertFalse($rule->coversService('dhl', 'P'));
        $this->assertSame([3], $rule->regions);
        $this->assertSame([10, 11], $rule->products);
        $this->assertSame([4], $rule->categories);
        $this->assertSame([7, 8], $rule->collections);
        $this->assertSame(FreeShippingMixedCartEnum::PRORATED, $rule->mixedCart);
    }

    public function testARegionCurrencyWithoutAValueHasNoMinimum(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, ['min_subtotal' => ['USD' => 100]]);

        $this->assertNull($this->rulesOf($company)[0]->minSubtotalFor('DOP'));
    }

    public function testARuleWithoutConditionsHasNoMinimumAndCoversEverything(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, []);

        $rule = $this->rulesOf($company)[0];

        $this->assertFalse($rule->hasMinimum());
        $this->assertTrue($rule->coversCountry('ES'));
    }

    public function testRulesComeInIdOrder(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, [['categories' => [4, 5]], ['countries' => ['US']]]);

        $rules = $this->rulesOf($company);

        $this->assertCount(2, $rules);
        $this->assertSame([4, 5], $rules[0]->categories);
        $this->assertSame(['US'], $rules[1]->countries);
    }

    public function testOnlyTheCompanyRulesAreLoaded(): void
    {
        $company = Companies::factory()->create();
        $other = Companies::factory()->create();
        $this->createFreeShippingRules($other, ['countries' => ['US']]);

        $this->assertSame([], $this->rulesOf($company));
    }

    public function testACouponRuleKeepsItsFiltersAndDropsTheMinimum(): void
    {
        $company = Companies::factory()->create();
        $created = $this->createFreeShippingRule($company, ['min_subtotal' => ['USD' => 100], 'countries' => ['US']]);

        $rule = FreeShippingRulesRepository::find(app(Apps::class), $company, (int) $created->getId())->withoutMinimum();

        $this->assertFalse($rule->hasMinimum());
        $this->assertSame(['US'], $rule->countries);
        $this->assertSame($created->getId(), $rule->id);
    }

    public function testTheCustomerAmountIsTheCarrierPriceTimesTheShare(): void
    {
        $this->assertSame(15.0, new FreeShippingRuleEvaluator()->customerAmountFor(20.0, 0.75));
        $this->assertSame(0.0, new FreeShippingRuleEvaluator()->customerAmountFor(20.0, 0.0));
    }

    public function testASnapshotStoredByAReaderThatStartedBeforeAWriteIsNeverServed(): void
    {
        $company = Companies::factory()->create();
        $rule = $this->createFreeShippingRule($company, ['countries' => ['US']]);
        $appId = app(Apps::class)->getId();
        $this->assertCount(1, $this->rulesOf($company));
        $generationBeforeTheWrite = Cache::get('free-shipping-rules-generation:' . $appId . ':' . $company->getId());
        $staleSnapshot = Cache::get(
            'free-shipping-rules:' . $appId . ':' . $company->getId() . ':' . $generationBeforeTheWrite
        );

        $rule->is_active = false;
        $rule->saveOrFail();
        FreeShippingRulesRepository::forget($appId, $company->getId());
        Cache::put(
            'free-shipping-rules:' . $appId . ':' . $company->getId() . ':' . $generationBeforeTheWrite,
            $staleSnapshot,
            3600
        );

        $this->assertSame([], $this->rulesOf($company));
    }

    private function rulesOf(Companies $company): array
    {
        return FreeShippingRulesRepository::forCompany(app(Apps::class), $company);
    }
}
