<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Money;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Discounts\Models\Discount;
use Kanvas\Souk\Shipping\Actions\BuildShipmentRequestAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRuleEvaluator;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingMixedCartEnum;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingReasonEnum;
use Kanvas\Souk\Shipping\FreeShipping\Repositories\FreeShippingRulesRepository;
use Kanvas\Souk\Shipping\FreeShipping\Services\FreeShippingEligibilityService;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;

class ApplyFreeShippingRuleAction
{
    public const string COUPON_ATTRIBUTE = 'free_shipping';

    public const string COUPON_RULE_ATTRIBUTE = 'free_shipping_rule_id';

    public const string COUPON_COMPANY_ATTRIBUTE = 'free_shipping_company_id';

    private ?array $variantsById = null;

    public function __construct(
        protected AppInterface $app,
        protected Cart $cart,
        protected CompanyInterface $company,
        protected Regions $region,
        protected ShippingDestination $destination,
        protected ShipmentRequest $request,
        protected array $quotes,
    ) {
    }

    public static function couponMarker(Discount $discount): CartCondition
    {
        return new CartCondition([
            'name' => $discount->code,
            'type' => CalculateFreeShippingSubtotalAction::DISCOUNT_TYPE,
            'target' => 'subtotal',
            'value' => '-0',
            'order' => 1,
            'attributes' => [
                'discount_code' => $discount->code,
                'discount_type' => $discount->discountType->name,
                self::COUPON_ATTRIBUTE => true,
                self::COUPON_RULE_ATTRIBUTE => $discount->free_shipping_rule_id,
                self::COUPON_COMPANY_ATTRIBUTE => $discount->companies_id,
            ],
        ]);
    }

    public function execute(): array
    {
        $candidates = $this->candidates();

        if ($candidates === [] || $this->quotes === []) {
            return $this->quotes;
        }

        $matches = $this->matchingShares($candidates);

        return $matches === [] ? $this->quotes : $this->rewrite($matches);
    }

    private function candidates(): array
    {
        $candidates = [];
        $coupon = new ResolveFreeShippingCouponAction($this->app, $this->company, $this->cart)->execute();
        $couponRule = $coupon === null ? null : $this->couponRule($coupon);

        if ($couponRule !== null) {
            $candidates[] = [
                'rule' => $couponRule,
                'reason' => FreeShippingReasonEnum::COUPON,
                'code' => $coupon->code,
            ];
        }

        foreach (FreeShippingRulesRepository::forCompany($this->app, $this->company) as $rule) {
            $candidates[] = ['rule' => $rule, 'reason' => FreeShippingReasonEnum::THRESHOLD, 'code' => null];
        }

        return array_values(array_filter(
            $candidates,
            fn (array $candidate): bool => $candidate['rule']->coversDestination($this->destination, $this->region)
        ));
    }

    private function couponRule(Discount $coupon): ?FreeShippingRuleEvaluator
    {
        if ($coupon->free_shipping_rule_id === null) {
            return FreeShippingRuleEvaluator::forCoupon();
        }

        return FreeShippingRulesRepository::find($this->app, $this->company, (int) $coupon->free_shipping_rule_id)
            ?->withoutMinimum();
    }

    private function matchingShares(array $candidates): array
    {
        $rules = array_column($candidates, 'rule');
        $eligibility = new FreeShippingEligibilityService($this->request->variants);
        $attributeEligibility = $eligibility->eligibilityByVariant();
        $categoryIds = array_any($rules, fn (FreeShippingRuleEvaluator $rule): bool => $rule->usesCategories())
            ? $eligibility->categoryIdsByProduct()
            : [];
        $tagIds = array_any($rules, fn (FreeShippingRuleEvaluator $rule): bool => $rule->usesCollections())
            ? $eligibility->tagIdsByProduct()
            : [];
        $matches = [];

        foreach ($candidates as ['rule' => $rule, 'reason' => $reason, 'code' => $code]) {
            $scope = $this->scopeFor(
                $rule,
                $attributeEligibility,
                $categoryIds,
                $tagIds
            );

            if (! in_array(true, $scope, true)) {
                continue;
            }

            if (! $this->withinSubtotalBounds($rule, $scope)) {
                continue;
            }

            $customerShare = $this->customerShare($rule, $scope);

            if ($customerShare !== null) {
                $matches[] = ['rule' => $rule, 'share' => $customerShare, 'reason' => $reason, 'code' => $code];
            }
        }

        return $matches;
    }

    private function scopeFor(
        FreeShippingRuleEvaluator $rule,
        array $attributeEligibility,
        array $categoryIds,
        array $tagIds
    ): array {
        $scope = [];
        $currency = (string) $this->region->currency?->code;
        $unitPrices = $this->unitPrices();

        foreach ($this->request->variants as $variant) {
            $productId = (int) $variant->products_id;

            $scope[$variant->getId()] = ($attributeEligibility[$variant->getId()] ?? true)
                && $rule->inScope($variant, $categoryIds[$productId] ?? [], $tagIds[$productId] ?? [])
                && $rule->acceptsUnitPrice($unitPrices[$variant->getId()] ?? 0.0, $currency);
        }

        return $scope;
    }

    private function withinSubtotalBounds(FreeShippingRuleEvaluator $rule, array $scope): bool
    {
        if (! $rule->hasMinimum() && ! $rule->hasMaximum()) {
            return true;
        }

        $currency = (string) $this->region->currency?->code;
        $minimum = $rule->minSubtotalFor($currency);
        $maximum = $rule->maxSubtotalFor($currency);

        if (($rule->hasMinimum() && $minimum === null) || ($rule->hasMaximum() && $maximum === null)) {
            return false;
        }

        $subtotal = Money::of(new CalculateFreeShippingSubtotalAction($this->cart, $scope)->execute());

        return ($minimum === null || $subtotal->isGreaterThanOrEqualTo(Money::of($minimum)))
            && ($maximum === null || $subtotal->isLessThanOrEqualTo(Money::of($maximum)));
    }

    private function unitPrices(): array
    {
        $prices = [];

        foreach ($this->cart->getContent() as $item) {
            $prices[(int) $item['id']] = (float) $item['price'];
        }

        return $prices;
    }

    private function customerShare(FreeShippingRuleEvaluator $rule, array $scope): ?float
    {
        if (! in_array(false, $scope, true)) {
            return 0.0;
        }

        $totalWeight = 0.0;
        $ineligibleWeight = 0.0;
        $variantsById = $this->variantsById();

        foreach ($this->cart->getContent() as $item) {
            $weight = BuildShipmentRequestAction::shippableWeight($variantsById[(int) $item['id']])
                * (float) $item['quantity'];
            $totalWeight += $weight;

            if (! ($scope[(int) $item['id']] ?? true)) {
                $ineligibleWeight += $weight;
            }
        }

        if ($rule->mixedCart === FreeShippingMixedCartEnum::ALL_OR_NOTHING || $totalWeight <= 0) {
            return null;
        }

        return $ineligibleWeight / $totalWeight;
    }

    private function rewrite(array $matches): array
    {
        $cheapest = $this->cheapestCarrierQuote();
        $rewritten = array_map(
            function (ShippingQuote $quote) use ($matches, $cheapest): ShippingQuote {
                $match = $this->bestMatchFor($quote, $matches, $cheapest);

                return $match === null ? $quote : $this->rewriteQuote($quote, $match);
            },
            $this->quotes
        );

        usort($rewritten, fn (ShippingQuote $a, ShippingQuote $b): int => $a->amount <=> $b->amount);

        return $rewritten;
    }

    private function bestMatchFor(ShippingQuote $quote, array $matches, ?ShippingQuote $cheapest): ?array
    {
        $best = null;

        foreach ($matches as $match) {
            if (! $this->qualifies($match['rule'], $quote, $cheapest)) {
                continue;
            }

            $amount = $match['rule']->customerAmountFor($quote->amount, $match['share']);

            if ($best === null || $amount < $best['amount']) {
                $best = [...$match, 'amount' => $amount];
            }
        }

        return $best;
    }

    private function qualifies(FreeShippingRuleEvaluator $rule, ShippingQuote $quote, ?ShippingQuote $cheapest): bool
    {
        if ($quote->provider === ShippingQuote::FREE) {
            return false;
        }

        return ($rule->wantsCheapestOnly() && $quote === $cheapest)
            || $rule->coversService(
                $quote->provider,
                $quote->serviceCode,
                $quote->meta[ShippingConditionEnum::TIER->value] ?? null
            );
    }

    private function cheapestCarrierQuote(): ?ShippingQuote
    {
        $cheapest = null;

        foreach ($this->quotes as $quote) {
            if ($quote->provider === ShippingQuote::FREE) {
                continue;
            }

            if ($cheapest === null || $quote->amount < $cheapest->amount) {
                $cheapest = $quote;
            }
        }

        return $cheapest;
    }

    private function rewriteQuote(ShippingQuote $quote, array $match): ShippingQuote
    {
        $rule = $match['rule'];

        return new ShippingQuote(
            provider: $quote->provider,
            serviceCode: $quote->serviceCode,
            serviceName: $quote->serviceName,
            amount: $match['amount'],
            currency: $quote->currency,
            transitMinDays: $quote->transitMinDays,
            transitMaxDays: $quote->transitMaxDays,
            meta: [
                ...$quote->meta,
                ShippingConditionEnum::CARRIER_AMOUNT->value => $quote->amount,
                ShippingConditionEnum::FREE_SHIPPING_REASON->value => $match['reason']->value,
                ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value => $rule->id,
                ShippingConditionEnum::FREE_SHIPPING_RULE_NAME->value => $rule->name,
                ShippingConditionEnum::FREE_SHIPPING_COUPON_CODE->value => $match['code'],
            ],
            bookingMeta: $quote->bookingMeta,
        );
    }

    private function variantsById(): array
    {
        if ($this->variantsById !== null) {
            return $this->variantsById;
        }

        $this->variantsById = [];

        foreach ($this->request->variants as $variant) {
            $this->variantsById[(int) $variant->getId()] = $variant;
        }

        return $this->variantsById;
    }
}
