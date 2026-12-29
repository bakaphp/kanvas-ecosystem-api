<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Actions;

use Baka\Support\Money;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;
use Wearepixel\Cart\ItemCollection;

class CalculateFreeShippingSubtotalAction
{
    public const string DISCOUNT_TYPE = 'discount';

    public function __construct(
        protected Cart $cart,
        protected array $eligibility,
    ) {
    }

    public function execute(): float
    {
        $itemsSum = $this->sumItems(onlyEligible: false);
        $subtotal = $this->sumItems(onlyEligible: true);

        $discounts = $this->cart->getConditionsByType(self::DISCOUNT_TYPE)
            ->filter(fn (CartCondition $condition): bool => $this->appliesToSubtotal($condition, $itemsSum))
            ->sortBy(fn (CartCondition $condition): int => $condition->getOrder());

        foreach ($discounts as $discount) {
            $subtotal = $discount->applyCondition($subtotal);
        }

        return Money::cents($subtotal);
    }

    private function sumItems(bool $onlyEligible): float
    {
        $prices = $this->cart->getContent()
            ->filter(fn (ItemCollection $item): bool => ! $onlyEligible || ($this->eligibility[$item['id']] ?? true))
            ->map(fn (ItemCollection $item): float => (float) $item->getPriceSumWithConditions(false))
            ->all();

        return Money::sum(...$prices)->toFloat();
    }

    private function appliesToSubtotal(CartCondition $condition, float $itemsSum): bool
    {
        return $condition->getTarget() === 'subtotal'
            && ($condition->getMinimum() === null || $condition->getMinimum() <= $itemsSum)
            && ($condition->getMaximum() === null || $condition->getMaximum() >= $itemsSum);
    }
}
