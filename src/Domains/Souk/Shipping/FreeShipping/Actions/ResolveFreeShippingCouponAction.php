<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Souk\Discounts\Models\Discount;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;

class ResolveFreeShippingCouponAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected Cart $cart,
        protected ?UserInterface $user = null,
    ) {
    }

    public static function markerIn(Cart $cart): ?CartCondition
    {
        return $cart->getConditionsByType(CalculateFreeShippingSubtotalAction::DISCOUNT_TYPE)
            ->first(self::isMarker(...));
    }

    public static function isMarker(CartCondition $condition): bool
    {
        return ($condition->getAttributes()[ApplyFreeShippingRuleAction::COUPON_ATTRIBUTE] ?? false) === true;
    }

    public function execute(): ?Discount
    {
        $marker = self::markerIn($this->cart);

        if ($marker === null || ! $this->issuedForThisCompany($marker)) {
            return null;
        }

        $discount = Discount::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->activeWithCode((string) $marker->getName())
            ->first();

        return $discount !== null && $this->stillQualifies($discount, $marker) ? $discount : null;
    }

    private function issuedForThisCompany(CartCondition $marker): bool
    {
        $issuer = $marker->getAttributes()[ApplyFreeShippingRuleAction::COUPON_COMPANY_ATTRIBUTE] ?? null;

        return $issuer !== null && (int) $issuer === (int) $this->company->getId();
    }

    private function stillQualifies(Discount $discount, CartCondition $marker): bool
    {
        $ruleId = $marker->getAttributes()[ApplyFreeShippingRuleAction::COUPON_RULE_ATTRIBUTE] ?? null;

        return $discount->discountType?->isFreeShipping() === true
            && $discount->canBeUsed()
            && self::idOrNull($discount->free_shipping_rule_id) === self::idOrNull($ruleId)
            && $discount->meetsMinimumOrderValue($this->cart->getSubTotalWithoutConditions(false))
            && ! ($this->user !== null && $discount->is_one_per_customer && $discount->hasBeenUsedBy($this->user));
    }

    private static function idOrNull(mixed $id): ?int
    {
        return $id === null ? null : (int) $id;
    }
}
