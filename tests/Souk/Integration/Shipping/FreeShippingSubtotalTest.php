<?php

declare(strict_types=1);

namespace Tests\Souk\Integration\Shipping;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\Actions\CalculateFreeShippingSubtotalAction;
use Kanvas\Souk\Shipping\FreeShipping\Services\FreeShippingEligibilityService;
use Tests\GraphQL\Inventory\Traits\InventoryCases;
use Tests\Souk\Concerns\BuildsShippingCart;
use Tests\TestCase;
use Wearepixel\Cart\CartCondition;

final class FreeShippingSubtotalTest extends TestCase
{
    use BuildsShippingCart;
    use DatabaseTransactions;
    use InventoryCases;

    protected $connectionsToTransact = [null, 'ecosystem', 'inventory'];

    public function testASingleEligibleLineIsTheSubtotal(): void
    {
        $cart = $this->shippingCart([[1, 40.0, 2], [2, 10.0, 1]]);

        $this->assertSame(90.0, new CalculateFreeShippingSubtotalAction($cart, [])->execute());
    }

    public function testANonEligibleLineIsLeftOut(): void
    {
        $cart = $this->shippingCart([[1, 40.0, 2], [2, 10.0, 1]]);

        $this->assertSame(80.0, new CalculateFreeShippingSubtotalAction($cart, [1 => true, 2 => false])->execute());
    }

    public function testFixedAndPercentageDiscountsLowerTheSubtotal(): void
    {
        $cart = $this->shippingCart([[1, 100.0, 1]]);
        $cart->condition($this->discount('FIXED', '-10'));
        $cart->condition($this->discount('PERCENT', '-10%'));

        $this->assertSame(81.0, new CalculateFreeShippingSubtotalAction($cart, [])->execute());
    }

    public function testADiscountBelowItsMinimumIsNotCounted(): void
    {
        $cart = $this->shippingCart([[1, 100.0, 1]]);
        $cart->condition($this->discount('BIG', '-50', minimum: 500));

        $this->assertSame(100.0, new CalculateFreeShippingSubtotalAction($cart, [])->execute());
    }

    public function testAShippingAndTaxConditionNeverRaiseTheSubtotal(): void
    {
        $cart = $this->shippingCart([[1, 100.0, 1]]);
        $cart->condition(new CartCondition([
            'name' => ShippingConditionEnum::NAME->value,
            'type' => ShippingConditionEnum::TYPE->value,
            'target' => ShippingConditionEnum::TARGET->value,
            'value' => '+25',
        ]));
        $cart->condition(new CartCondition([
            'name' => 'Tax',
            'type' => 'tax',
            'target' => 'subtotal',
            'value' => '+18%',
        ]));

        $this->assertSame(100.0, new CalculateFreeShippingSubtotalAction($cart, [])->execute());
    }

    public function testAProductMarkedNotEligibleIsExcludedAndTheRestIsEligible(): void
    {
        $eligible = $this->variantOfProduct(null);
        $falseText = $this->variantOfProduct('false');
        $zero = $this->variantOfProduct('0');
        $yes = $this->variantOfProduct('yes');

        $eligibility = new FreeShippingEligibilityService([$eligible, $falseText, $zero, $yes])->eligibilityByVariant();

        $this->assertSame(
            [$eligible->getId() => true, $falseText->getId() => false, $zero->getId() => false, $yes->getId() => true],
            $eligibility
        );
    }

    private function discount(string $name, string $value, int $minimum = 0): CartCondition
    {
        return new CartCondition([
            'name' => $name,
            'type' => CalculateFreeShippingSubtotalAction::DISCOUNT_TYPE,
            'target' => 'subtotal',
            'value' => $value,
            'minimum' => $minimum,
            'order' => 1,
        ]);
    }
}
