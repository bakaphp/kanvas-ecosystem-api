<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Locations\Models\Countries;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Discounts\Models\DiscountType;
use Kanvas\Souk\Shipping\Actions\GetShippingQuotesAction;
use Kanvas\Souk\Shipping\Contracts\ShippingRateProviderInterface;
use Kanvas\Souk\Shipping\DataTransferObject\Parcel;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ApplyFreeShippingRuleAction;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\Integrations;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\DataCollection;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\BuildsShippingCart;
use Tests\Souk\Concerns\CreatesFreeShippingRules;
use Tests\TestCase;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;

final class ApplyFreeShippingRuleActionTest extends TestCase
{
    use BuildsShippingCart;
    use CreatesFreeShippingRules;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'workflow', 'ecosystem', 'commerce', 'social', 'inventory'];

    public static int $providerCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::$providerCalls = 0;
    }

    public function testACartUnderTheMinimumKeepsEveryPrice(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 100]]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 20.0, 2]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
        $this->assertArrayNotHasKey(ShippingConditionEnum::FREE_SHIPPING_REASON->value, $quotes[0]->meta);
    }

    public function testACartAtTheMinimumShipsTheCheapestServiceFreeAndKeepsTheExpressPriced(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 100]]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 2]]), $this->carrierQuotes());

        $this->assertSame(['std', 'exp'], $this->services($quotes));
        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
        $this->assertSame(20.0, $quotes[0]->meta[ShippingConditionEnum::CARRIER_AMOUNT->value]);
        $this->assertSame('threshold', $quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_REASON->value]);
    }

    public function testTheCheapestIsChosenOnTheCarrierPriceWhateverTheInputOrder(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 10]]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), array_reverse($this->carrierQuotes()));

        $this->assertSame(['std', 'exp'], $this->services($quotes));
        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
    }

    public function testAListedServiceShipsFreeToo(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 10], 'services' => ['carrier:exp']]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());

        $this->assertSame(['exp', 'std'], $this->services($quotes));
        $this->assertSame([0.0, 20.0], $this->amounts($quotes));
    }

    public function testAnotherCountryKeepsEveryPrice(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 10], 'countries' => ['DO']]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testARegionCurrencyWithoutAMinimumKeepsEveryPrice(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['DOP' => 10]]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testNoSettingLeavesTheQuotesUntouched(): void
    {
        $quotes = $this->carrierQuotes();
        $cart = $this->shippingCart([[1, 500.0, 1]]);

        $this->assertSame($quotes, $this->apply(Companies::factory()->create(), $cart, $quotes));
    }

    public function testTheBookingMetaOfTheFreeQuoteIsKept(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 10]]);
        $quote = new ShippingQuote(
            provider: 'carrier',
            serviceCode: 'N',
            serviceName: 'Express',
            amount: 30.0,
            currency: 'USD',
            transitMaxDays: 3,
            bookingMeta: ['product_code' => 'N', 'signature_code' => 'SD'],
        );

        $free = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), [$quote])[0];

        $this->assertSame(0.0, $free->amount);
        $this->assertSame('carrier', $free->provider);
        $this->assertSame('N', $free->serviceCode);
        $this->assertSame(3, $free->transitMaxDays);
        $this->assertSame(['product_code' => 'N', 'signature_code' => 'SD'], $free->bookingMeta);
        $this->assertSame(30.0, $free->meta[ShippingConditionEnum::CARRIER_AMOUNT->value]);
    }

    public function testAMixedCartPaysFullPriceUnderAllOrNothing(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 10], 'mixed_cart' => 'all_or_nothing']);

        $this->assertSame([20.0, 50.0], $this->amounts($this->applyMixedCart($company)));
    }

    public function testAMixedCartPaysTheNonEligibleWeightShareWhenProrated(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 10], 'mixed_cart' => 'prorated']);

        $quotes = $this->applyMixedCart($company);

        $this->assertSame([15.0, 50.0], $this->amounts($quotes));
        $this->assertSame(20.0, $quotes[0]->meta[ShippingConditionEnum::CARRIER_AMOUNT->value]);
    }

    public function testTheMinimumOnlyCountsEligibleItems(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 100], 'mixed_cart' => 'prorated']);
        $eligible = $this->variantOfProduct(null, 1.0);
        $ineligible = $this->variantOfProduct('false', 3.0);
        $cart = $this->shippingCart([[$eligible->getId(), 60.0, 1], [$ineligible->getId(), 100.0, 1]]);

        $quotes = $this->apply(
            $company,
            $cart,
            $this->carrierQuotes(),
            [$eligible, $ineligible]
        );

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testTwoCartsNeverShareAFreeQuoteThroughTheProviderCache(): void
    {
        $company = $this->companyWithApiIntegration();
        $this->createFreeShippingRules($company, ['min_subtotal' => ['USD' => 100]]);
        app()->bind('shipping_provider.cache-fake', fn () => $this->cacheFakeProvider());
        app()->instance(ShippingProviderFactory::API_PROVIDER_NAMES, ['cache-fake']);
        $request = $this->requestFor([$this->variant(1, 1.0)]);

        $over = $this->applyFromProviders($company, $this->shippingCart([[1, 150.0, 1]]), $request);
        $under = $this->applyFromProviders($company, $this->shippingCart([[1, 40.0, 1]]), $request);

        $this->assertSame(1, self::$providerCalls);
        $this->assertSame(0.0, $over[0]->amount);
        $this->assertSame(35.0, $under[0]->amount);
    }

    public function testAMissingMinimumMeansTheRuleAppliesAtAnyAmount(): void
    {
        $company = $this->companyWithRule(['countries' => ['US']]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 1.0, 1]]), $this->carrierQuotes());

        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
    }

    public function testAnEmptyMinimumMapMeansNoMinimum(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => []]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 1.0, 1]]), $this->carrierQuotes());

        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
    }

    public function testAProductRuleOnlyFreesACartOfThatProduct(): void
    {
        $inScope = $this->variantOfProduct(null);
        $other = $this->variantOfProduct(null);
        $company = $this->companyWithRule(['products' => [(int) $inScope->products_id]]);

        $free = $this->applyVariants($company, [$inScope]);
        $paid = $this->applyVariants($company, [$other]);

        $this->assertSame([0.0, 50.0], $this->amounts($free));
        $this->assertSame([20.0, 50.0], $this->amounts($paid));
    }

    public function testACategoryRuleOnlyFreesACartOfThatCategory(): void
    {
        $inScope = $this->variantOfProduct(null);
        $other = $this->variantOfProduct(null);
        $categoryId = $this->categorize($inScope);
        $company = $this->companyWithRule(['categories' => [$categoryId]]);

        $this->assertSame([0.0, 50.0], $this->amounts($this->applyVariants($company, [$inScope])));
        $this->assertSame([20.0, 50.0], $this->amounts($this->applyVariants($company, [$other])));
    }

    public function testACollectionRuleMatchesTheProductTagIds(): void
    {
        $inScope = $this->variantOfProduct(null);
        $other = $this->variantOfProduct(null);
        $tagId = $this->tag($inScope);
        $company = $this->companyWithRule(['collections' => [$tagId]]);

        $this->assertSame([0.0, 50.0], $this->amounts($this->applyVariants($company, [$inScope])));
        $this->assertSame([20.0, 50.0], $this->amounts($this->applyVariants($company, [$other])));
    }

    public function testARegionRuleMatchesTheCartRegionId(): void
    {
        $company = $this->companyWithRule(['regions' => [7]]);
        $cart = $this->shippingCart([[1, 50.0, 1]]);

        $inRegion = $this->apply(
            company: $company,
            cart: $cart,
            quotes: $this->carrierQuotes(),
            regionId: 7,
        );
        $otherRegion = $this->apply(
            company: $company,
            cart: $cart,
            quotes: $this->carrierQuotes(),
            regionId: 8,
        );

        $this->assertSame([0.0, 50.0], $this->amounts($inRegion));
        $this->assertSame([20.0, 50.0], $this->amounts($otherRegion));
    }

    public function testEveryFilterOfARuleMustMatch(): void
    {
        $company = $this->companyWithRule(['countries' => ['US'], 'regions' => [7]]);

        $quotes = $this->apply(
            company: $company,
            cart: $this->shippingCart([[1, 50.0, 1]]),
            quotes: $this->carrierQuotes(),
            regionId: 8,
        );

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testAnyRuleOfTheListFreesTheCart(): void
    {
        $company = $this->companyWithRule([
            ['countries' => ['DO']],
            ['countries' => ['US'], 'min_subtotal' => ['USD' => 100]],
        ]);

        $under = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());
        $over = $this->apply($company, $this->shippingCart([[1, 150.0, 1]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($under));
        $this->assertSame([0.0, 50.0], $this->amounts($over));
    }

    public function testEachQuoteGetsTheLowestPriceOfTheRulesThatCoverIt(): void
    {
        $inScope = $this->variantOfProduct(null, 1.0);
        $outOfScope = $this->variantOfProduct(null, 3.0);
        $categoryId = $this->categorize($inScope);
        $company = $this->companyWithRule([
            ['categories' => [$categoryId], 'mixed_cart' => 'prorated'],
            ['services' => ['carrier:exp']],
        ]);

        $quotes = $this->applyVariants($company, [$inScope, $outOfScope]);

        $this->assertSame(['exp', 'std'], $this->services($quotes));
        $this->assertSame([0.0, 15.0], $this->amounts($quotes));
    }

    public function testTheCheaperRuleWinsOnTheSameQuote(): void
    {
        $inScope = $this->variantOfProduct(null, 1.0);
        $outOfScope = $this->variantOfProduct(null, 3.0);
        $categoryId = $this->categorize($inScope);
        $company = $this->companyWithRule([
            ['categories' => [$categoryId], 'mixed_cart' => 'prorated'],
            ['countries' => ['US']],
        ]);

        $quotes = $this->applyVariants($company, [$inScope, $outOfScope]);

        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
    }

    public function testTheMinimumOnlyCountsTheItemsInScope(): void
    {
        $inScope = $this->variantOfProduct(null, 1.0);
        $outOfScope = $this->variantOfProduct(null, 1.0);
        $categoryId = $this->categorize($inScope);
        $company = $this->companyWithRule([
            'categories' => [$categoryId],
            'min_subtotal' => ['USD' => 100],
            'mixed_cart' => 'prorated',
        ]);
        $cart = $this->shippingCart([[$inScope->getId(), 60.0, 1], [$outOfScope->getId(), 100.0, 1]]);

        $quotes = $this->apply(
            $company,
            $cart,
            $this->carrierQuotes(),
            [$inScope, $outOfScope]
        );

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testAnOutOfScopeItemMakesAMixedCartPayUnderAllOrNothing(): void
    {
        $inScope = $this->variantOfProduct(null, 1.0);
        $outOfScope = $this->variantOfProduct(null, 1.0);
        $categoryId = $this->categorize($inScope);
        $company = $this->companyWithRule(['categories' => [$categoryId]]);

        $quotes = $this->applyVariants($company, [$inScope, $outOfScope]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testACartWithNothingInScopeKeepsEveryPrice(): void
    {
        $company = $this->companyWithRule(['products' => [999999999], 'mixed_cart' => 'prorated']);

        $quotes = $this->applyVariants($company, [$this->variantOfProduct(null)]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
        $this->assertArrayNotHasKey(ShippingConditionEnum::FREE_SHIPPING_REASON->value, $quotes[0]->meta);
    }

    public function testACouponWithoutARuleFreesTheCheapestServiceWhateverTheRulesSay(): void
    {
        $other = $this->variantOfProduct(null);
        $company = $this->companyWithRule(['countries' => ['DO'], 'min_subtotal' => ['USD' => 1000]]);

        $quotes = $this->applyVariants($company, [$other], coupon: true);

        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
        $this->assertSame('coupon', $quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_REASON->value]);
        $this->assertNull($quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
        $this->assertNull($quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_NAME->value]);
    }

    public function testACouponNamingARuleAppliesThatRuleWithoutItsMinimum(): void
    {
        $inScope = $this->variantOfProduct(null);
        $other = $this->variantOfProduct(null);
        $categoryId = $this->categorize($inScope);
        $company = Companies::factory()->create();
        $rule = $this->createFreeShippingRule(
            $company,
            ['categories' => [$categoryId], 'min_subtotal' => ['USD' => 1000], 'services' => ['carrier:exp']],
            ['name' => 'Tools']
        );

        $covered = $this->applyVariants(
            $company,
            [$inScope],
            coupon: true,
            couponRuleId: (int) $rule->getId()
        );
        $uncovered = $this->applyVariants(
            $company,
            [$other],
            coupon: true,
            couponRuleId: (int) $rule->getId()
        );

        $this->assertSame(['exp', 'std'], $this->services($covered));
        $this->assertSame([0.0, 20.0], $this->amounts($covered));
        $this->assertSame('coupon', $covered[0]->meta[ShippingConditionEnum::FREE_SHIPPING_REASON->value]);
        $this->assertSame($rule->getId(), $covered[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
        $this->assertSame('Tools', $covered[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_NAME->value]);
        $this->assertSame([20.0, 50.0], $this->amounts($uncovered));
    }

    public function testACouponNamingAnInactiveRuleFreesNothing(): void
    {
        $company = Companies::factory()->create();
        $rule = $this->createFreeShippingRule($company, [], ['is_active' => 0]);

        $quotes = $this->applyVariants(
            $company,
            [$this->variantOfProduct(null)],
            coupon: true,
            couponRuleId: (int) $rule->getId()
        );

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testThresholdRulesStillApplyNextToACouponWithoutARule(): void
    {
        $company = $this->companyWithRule(['services' => ['carrier:exp']]);

        $quotes = $this->applyVariants($company, [$this->variantOfProduct(null)], coupon: true);

        $this->assertSame([0.0, 0.0], $this->amounts($quotes));
    }

    public function testTheQuoteKeepsTheIdAndNameOfTheRuleThatFreedIt(): void
    {
        $company = Companies::factory()->create();
        $rule = $this->createFreeShippingRule($company, ['min_subtotal' => ['USD' => 10]], ['name' => 'Over ten']);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());

        $this->assertSame($rule->getId(), $quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
        $this->assertSame('Over ten', $quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_NAME->value]);
    }

    public function testRulesThatTieRecordTheLowestRuleId(): void
    {
        $company = Companies::factory()->create();
        $first = $this->createFreeShippingRule($company, ['countries' => ['US']], ['name' => 'First']);
        $this->createFreeShippingRule($company, ['min_subtotal' => ['USD' => 10]], ['name' => 'Second']);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());

        $this->assertSame($first->getId(), $quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
    }

    public function testAnInactiveRuleDoesNotApply(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRule($company, [], ['is_active' => 0]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 50.0, 1]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testARuleOnlyAppliesInsideItsDateWindow(): void
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRule($company, [], ['starts_at' => now()->addDay()]);
        $this->createFreeShippingRule($company, [], ['ends_at' => now()->subDay()]);
        $cart = $this->shippingCart([[1, 50.0, 1]]);

        $outside = $this->apply($company, $cart, $this->carrierQuotes());
        $this->createFreeShippingRule($company, [], ['starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $inside = $this->apply($company, $cart, $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($outside));
        $this->assertSame([0.0, 50.0], $this->amounts($inside));
    }

    public function testASavedRuleChangeReachesTheNextQuoteThroughTheCache(): void
    {
        $company = Companies::factory()->create();
        $rule = $this->createFreeShippingRule($company, ['min_subtotal' => ['USD' => 100]]);
        $cart = $this->shippingCart([[1, 50.0, 1]]);

        $before = $this->apply($company, $cart, $this->carrierQuotes());
        $rule->conditions()->first()->update(['amount' => 10]);
        $afterEdit = $this->apply($company, $cart, $this->carrierQuotes());
        $rule->delete();
        $afterDelete = $this->apply($company, $cart, $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($before));
        $this->assertSame([0.0, 50.0], $this->amounts($afterEdit));
        $this->assertSame([20.0, 50.0], $this->amounts($afterDelete));
    }

    public function testACheapItemIsOutOfScopeSoAllOrNothingPaysFullPrice(): void
    {
        $cheap = $this->variantOfProduct(null);
        $pricey = $this->variantOfProduct(null);
        $company = $this->companyWithRule(['min_item_price' => ['USD' => 50]]);
        $cart = $this->shippingCart([[$cheap->getId(), 20.0, 1], [$pricey->getId(), 60.0, 1]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$cheap, $pricey]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testACheapItemPaysItsWeightShareWhenProrated(): void
    {
        $cheap = $this->variantOfProduct(null, 1.0);
        $pricey = $this->variantOfProduct(null, 3.0);
        $company = $this->companyWithRule(['min_item_price' => ['USD' => 50], 'mixed_cart' => 'prorated']);
        $cart = $this->shippingCart([[$cheap->getId(), 20.0, 1], [$pricey->getId(), 60.0, 1]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$cheap, $pricey]);

        $this->assertSame([5.0, 50.0], $this->amounts($quotes));
    }

    public function testTheUnitPriceIsComparedNotTheLineTotal(): void
    {
        $variant = $this->variantOfProduct(null);
        $company = $this->companyWithRule(['min_item_price' => ['USD' => 50]]);
        $cart = $this->shippingCart([[$variant->getId(), 20.0, 5]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testAnItemAtTheExactMinimumPriceIsInScope(): void
    {
        $variant = $this->variantOfProduct(null);
        $company = $this->companyWithRule(['min_item_price' => ['USD' => 50]]);
        $cart = $this->shippingCart([[$variant->getId(), 50.0, 1]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);

        $this->assertSame([0.0, 50.0], $this->amounts($quotes));
    }

    public function testTheItemPriceFilterCombinesWithACategoryFilter(): void
    {
        $inCategory = $this->variantOfProduct(null, 1.0);
        $otherCategory = $this->variantOfProduct(null, 1.0);
        $company = $this->companyWithRule([
            'categories' => [$this->categorize($inCategory)],
            'min_item_price' => ['USD' => 50],
        ]);

        $cheapInside = $this->apply(
            $company,
            $this->shippingCart([[$inCategory->getId(), 20.0, 1]]),
            $this->carrierQuotes(),
            [$inCategory]
        );
        $priceyInside = $this->apply(
            $company,
            $this->shippingCart([[$inCategory->getId(), 60.0, 1]]),
            $this->carrierQuotes(),
            [$inCategory]
        );
        $priceyOutside = $this->apply(
            $company,
            $this->shippingCart([[$otherCategory->getId(), 60.0, 1]]),
            $this->carrierQuotes(),
            [$otherCategory]
        );

        $this->assertSame([20.0, 50.0], $this->amounts($cheapInside));
        $this->assertSame([0.0, 50.0], $this->amounts($priceyInside));
        $this->assertSame([20.0, 50.0], $this->amounts($priceyOutside));
    }

    public function testAnItemPriceInAnotherCurrencyMeansTheRuleDoesNotApply(): void
    {
        $company = $this->companyWithRule(['min_item_price' => ['DOP' => 1]]);

        $quotes = $this->applyVariants($company, [$this->variantOfProduct(null)]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testTheMinimumCountsOnlyItemsThatPassTheItemPrice(): void
    {
        $cheap = $this->variantOfProduct(null);
        $pricey = $this->variantOfProduct(null);
        $company = $this->companyWithRule([
            'min_item_price' => ['USD' => 50],
            'min_subtotal' => ['USD' => 100],
            'mixed_cart' => 'prorated',
        ]);
        $cart = $this->shippingCart([[$cheap->getId(), 40.0, 3], [$pricey->getId(), 60.0, 1]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$cheap, $pricey]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testACartAboveTheMaximumKeepsEveryPrice(): void
    {
        $company = $this->companyWithRule(['max_subtotal' => ['USD' => 100]]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 60.0, 2]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testACartAtOrBelowTheMaximumShipsFree(): void
    {
        $company = $this->companyWithRule(['max_subtotal' => ['USD' => 100]]);

        $below = $this->apply($company, $this->shippingCart([[1, 40.0, 2]]), $this->carrierQuotes());
        $exact = $this->apply($company, $this->shippingCart([[1, 50.0, 2]]), $this->carrierQuotes());

        $this->assertSame([0.0, 50.0], $this->amounts($below));
        $this->assertSame([0.0, 50.0], $this->amounts($exact));
    }

    public function testAMinAndMaxRangeFreesOnlyTheCartsInsideIt(): void
    {
        $company = $this->companyWithRule(['min_subtotal' => ['USD' => 50], 'max_subtotal' => ['USD' => 100]]);

        $under = $this->apply($company, $this->shippingCart([[1, 40.0, 1]]), $this->carrierQuotes());
        $inside = $this->apply($company, $this->shippingCart([[1, 75.0, 1]]), $this->carrierQuotes());
        $over = $this->apply($company, $this->shippingCart([[1, 120.0, 1]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($under));
        $this->assertSame([0.0, 50.0], $this->amounts($inside));
        $this->assertSame([20.0, 50.0], $this->amounts($over));
    }

    public function testAMaximumWithoutTheRegionCurrencyMeansTheRuleDoesNotApply(): void
    {
        $company = $this->companyWithRule(['max_subtotal' => ['DOP' => 1000]]);

        $quotes = $this->apply($company, $this->shippingCart([[1, 10.0, 1]]), $this->carrierQuotes());

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testACouponNamingARuleDropsTheMinimumButKeepsTheMaximum(): void
    {
        $company = Companies::factory()->create();
        $rule = $this->createFreeShippingRule(
            $company,
            ['min_subtotal' => ['USD' => 1000], 'max_subtotal' => ['USD' => 100]]
        );
        $variant = $this->variantOfProduct(null);

        $within = $this->apply(
            $company,
            $this->couponCart($company, [[$variant->getId(), 60.0, 1]], (int) $rule->getId()),
            $this->carrierQuotes(),
            [$variant]
        );
        $above = $this->apply(
            $company,
            $this->couponCart($company, [[$variant->getId(), 160.0, 1]], (int) $rule->getId()),
            $this->carrierQuotes(),
            [$variant]
        );

        $this->assertSame([0.0, 50.0], $this->amounts($within));
        $this->assertSame([20.0, 50.0], $this->amounts($above));
    }

    public function testACouponStopsFreeingShippingOnceTheCartDropsUnderItsOwnMinimum(): void
    {
        $company = Companies::factory()->create();
        $variant = $this->variantOfProduct(null);
        $cart = $this->couponCart($company, [[$variant->getId(), 150.0, 1]], null, ['min_order_value' => 100]);

        $above = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);
        $cart->update($variant->getId(), ['price' => 50.0]);
        $below = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);

        $this->assertSame([0.0, 50.0], $this->amounts($above));
        $this->assertSame([20.0, 50.0], $this->amounts($below));
    }

    public function testACouponIssuedByAnotherCompanyFreesNothing(): void
    {
        $issuer = Companies::factory()->create();
        $evaluated = Companies::factory()->create();
        $variant = $this->variantOfProduct(null);
        $cart = $this->couponCart($issuer, [[$variant->getId(), 60.0, 1]]);

        $quotes = $this->apply($evaluated, $cart, $this->carrierQuotes(), [$variant]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    public function testAMarkerWithoutTheIssuingCompanyFreesNothing(): void
    {
        $company = Companies::factory()->create();
        $variant = $this->variantOfProduct(null);
        $discount = $this->createFreeShippingCoupon($company);
        $cart = $this->shippingCart([[$variant->getId(), 60.0, 1]]);
        $cart->condition(new CartCondition([
            'name' => $discount->code,
            'type' => 'discount',
            'target' => 'subtotal',
            'value' => '-0',
            'attributes' => [
                ApplyFreeShippingRuleAction::COUPON_ATTRIBUTE => true,
                ApplyFreeShippingRuleAction::COUPON_RULE_ATTRIBUTE => null,
            ],
        ]));

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);

        $this->assertSame([20.0, 50.0], $this->amounts($quotes));
    }

    #[DataProvider('couponsThatStoppedQualifying')]
    public function testACouponThatStoppedQualifyingFreesNothing(string $change): void
    {
        $company = Companies::factory()->create();
        $variant = $this->variantOfProduct(null);
        $other = $this->createFreeShippingRule($company, ['countries' => ['US'], 'min_subtotal' => ['USD' => 1000]]);
        $discount = $this->createFreeShippingCoupon($company, ['free_shipping_rule_id' => $other->getId()]);
        $cart = $this->shippingCart([[$variant->getId(), 60.0, 1]]);
        $cart->condition(ApplyFreeShippingRuleAction::couponMarker($discount));

        $before = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);
        $discount->forceFill($this->changeFor($change))->save();
        $after = $this->apply($company, $cart, $this->carrierQuotes(), [$variant]);

        $this->assertSame([0.0, 50.0], $this->amounts($before));
        $this->assertSame([20.0, 50.0], $this->amounts($after));
    }

    public static function couponsThatStoppedQualifying(): array
    {
        return [
            'deactivated' => ['deactivated'],
            'expired' => ['expired'],
            'usage limit reached' => ['exhausted'],
            'rule reassigned' => ['reassigned'],
            'no longer free shipping' => ['retyped'],
            'deleted' => ['deleted'],
        ];
    }

    public function testTheTiedCustomerAmountKeepsTheFirstRuleInOrder(): void
    {
        $first = $this->variantOfProduct(null, 4999.0);
        $second = $this->variantOfProduct(null, 1.0);
        $third = $this->variantOfProduct(null, 5000.0);
        $company = Companies::factory()->create();
        [$narrow] = $this->createFreeShippingRules($company, [
            ['products' => [$first->products_id], 'mixed_cart' => 'prorated'],
        ]);
        $this->createFreeShippingRules($company, [
            ['products' => [$first->products_id, $second->products_id], 'mixed_cart' => 'prorated'],
        ]);
        $cart = $this->shippingCart([
            [$first->getId(), 10.0, 1],
            [$second->getId(), 10.0, 1],
            [$third->getId(), 10.0, 1],
        ]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$first, $second, $third]);

        $this->assertSame(10.0, $quotes[0]->amount);
        $this->assertSame($narrow->getId(), $quotes[0]->meta[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value]);
    }

    public function testAMissingWeightCountsAsTheShipmentFallbackWhenProrating(): void
    {
        $eligible = $this->variantOfProduct(null, 1.0);
        $ineligible = $this->variantOfProduct('false', 0.0);
        $company = $this->companyWithRule(['mixed_cart' => 'prorated']);
        $cart = $this->shippingCart([[$eligible->getId(), 60.0, 1], [$ineligible->getId(), 60.0, 1]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$eligible, $ineligible]);

        $this->assertSame([1.82, 50.0], $this->amounts($quotes));
    }

    public function testACartWhereEveryWeightIsMissingStillProrates(): void
    {
        $eligible = $this->variantOfProduct(null, 0.0);
        $ineligible = $this->variantOfProduct('false', 0.0);
        $company = $this->companyWithRule(['mixed_cart' => 'prorated']);
        $cart = $this->shippingCart([[$eligible->getId(), 60.0, 1], [$ineligible->getId(), 60.0, 1]]);

        $quotes = $this->apply($company, $cart, $this->carrierQuotes(), [$eligible, $ineligible]);

        $this->assertSame([10.0, 50.0], $this->amounts($quotes));
    }

    private function percentageType(): DiscountType
    {
        return DiscountType::firstOrCreate(['name' => 'Percentage'], ['description' => 'Percentage']);
    }

    private function changeFor(string $change): array
    {
        return match ($change) {
            'deactivated' => ['is_active' => false],
            'expired' => ['end_date' => now()->subMinute()],
            'exhausted' => ['usage_limit' => 1, 'usage_count' => 1],
            'reassigned' => ['free_shipping_rule_id' => null],
            'retyped' => ['discount_type_id' => $this->percentageType()->getId()],
            'deleted' => ['is_deleted' => true],
        };
    }

    private function couponCart(
        Companies $company,
        array $lines,
        ?int $couponRuleId = null,
        array $extra = []
    ): Cart {
        $cart = $this->shippingCart($lines);
        $cart->condition($this->couponMarker($company, $couponRuleId, $extra));

        return $cart;
    }

    private function couponMarker(Companies $company, ?int $couponRuleId = null, array $extra = []): CartCondition
    {
        return ApplyFreeShippingRuleAction::couponMarker(
            $this->createFreeShippingCoupon($company, ['free_shipping_rule_id' => $couponRuleId, ...$extra])
        );
    }

    private function applyVariants(
        Companies $company,
        array $variants,
        bool $coupon = false,
        ?int $couponRuleId = null
    ): array {
        $lines = array_map(fn (Variants $variant): array => [$variant->getId(), 60.0, 1], $variants);
        $cart = $coupon ? $this->couponCart($company, $lines, $couponRuleId) : $this->shippingCart($lines);

        return $this->apply($company, $cart, $this->carrierQuotes(), $variants);
    }

    private function amounts(array $quotes): array
    {
        return array_map(fn (ShippingQuote $quote): float => $quote->amount, $quotes);
    }

    private function services(array $quotes): array
    {
        return array_map(fn (ShippingQuote $quote): string => $quote->serviceCode, $quotes);
    }

    private function applyMixedCart(Companies $company): array
    {
        $eligible = $this->variantOfProduct(null, 1.0);
        $ineligible = $this->variantOfProduct('false', 3.0);
        $cart = $this->shippingCart([[$eligible->getId(), 60.0, 1], [$ineligible->getId(), 60.0, 1]]);

        return $this->apply(
            $company,
            $cart,
            $this->carrierQuotes(),
            [$eligible, $ineligible]
        );
    }

    private function applyFromProviders(Companies $company, Cart $cart, ShipmentRequest $request): array
    {
        $quotes = new GetShippingQuotesAction(
            app: app(Apps::class),
            company: $company,
            region: $this->region(),
            request: $request,
        )->execute();

        return $this->apply(
            $company,
            $cart,
            $quotes,
            $request->variants
        );
    }

    private function apply(
        Companies $company,
        Cart $cart,
        array $quotes,
        ?array $variants = null,
        int $regionId = 0
    ): array {
        $variants ??= array_map(
            fn (array $item): Variants => $this->variant((int) $item['id'], 1.0),
            array_values($cart->getContent()->toArray())
        );

        return new ApplyFreeShippingRuleAction(
            app: app(Apps::class),
            cart: $cart,
            company: $company,
            region: $this->region($regionId),
            destination: new ShippingDestination(countryCode: 'us'),
            request: $this->requestFor($variants),
            quotes: $quotes,
        )->execute();
    }

    private function requestFor(array $variants): ShipmentRequest
    {
        return new ShipmentRequest(
            destinationCountry: Countries::firstOrCreate(['code' => 'us'], ['name' => 'United States']),
            parcels: new DataCollection(Parcel::class, [new Parcel(weight: 1.0)]),
            variants: $variants,
        );
    }

    private function variant(int $id, float $weight): Variants
    {
        $variant = new Variants();
        $variant->id = $id;
        $variant->weight = $weight;

        return $variant;
    }

    private function region(int $id = 0): Regions
    {
        $region = new Regions();
        $region->id = $id;
        $region->setRelation('currency', new Currencies()->forceFill(['code' => 'USD']));

        return $region;
    }

    private function carrierQuotes(): array
    {
        return [
            new ShippingQuote(
                provider: 'carrier',
                serviceCode: 'std',
                serviceName: 'Standard',
                amount: 20.0,
                currency: 'USD',
            ),
            new ShippingQuote(
                provider: 'carrier',
                serviceCode: 'exp',
                serviceName: 'Express',
                amount: 50.0,
                currency: 'USD',
            ),
        ];
    }

    private function companyWithRule(array $rule): Companies
    {
        $company = Companies::factory()->create();
        $this->createFreeShippingRules($company, $rule);

        return $company;
    }

    private function companyWithApiIntegration(): Companies
    {
        $company = Companies::factory()->create();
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

    private function cacheFakeProvider(): ShippingRateProviderInterface
    {
        return new class () implements ShippingRateProviderInterface {
            public function name(): string
            {
                return 'cache-fake';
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
                ApplyFreeShippingRuleActionTest::$providerCalls++;

                return [
                    new ShippingQuote(
                        provider: 'cache-fake',
                        serviceCode: 'std',
                        serviceName: 'Standard',
                        amount: 35.0,
                        currency: 'USD',
                    ),
                ];
            }
        };
    }
}
