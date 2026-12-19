<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations\Cart;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Cart\Actions\AddToCartAction;
use Kanvas\Souk\Cart\Enums\CartConditionEnum;
use Kanvas\Souk\Cart\Services\CartService;
use Kanvas\Souk\Discounts\Services\DiscountService;
use Kanvas\Souk\Shipping\Actions\RequoteCartShippingForShopperAction;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ApplyFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\CalculateFreeShippingSubtotalAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ResolveFreeShippingCouponAction;
use Kanvas\Souk\Taxes\Actions\EstimateCartTaxAction;
use Throwable;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;

class CartManagementMutation
{
    public function add(mixed $root, array $request): array
    {
        $user = auth()->user();
        $company = $user ? LocationContext::shoppingCompany($user) : LocationContext::company();

        if (! $company) {
            throw new ModelNotFoundException('No company found');
        }

        $currentUserCompany = $company;
        $app = app(Apps::class);
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $addToCartAction = new AddToCartAction($app, $currentUserCompany, $user);

        return $addToCartAction->execute($cart, $request['items']);
    }

    public function update(mixed $root, array $request): array
    {
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        if (! $cart->has($request['variant_id'])) {
            return [];
        }

        $updateData = [
            'quantity' => $request['quantity'],
        ];

        // Only handle attributes if they are provided in the request
        if (isset($request['attributes']) && ! empty($request['attributes'])) {
            // Get current item to preserve existing attributes
            $currentItem = $cart->get($request['variant_id']);
            $existingAttributes = $currentItem['attributes'] ?? [];

            // Merge existing attributes with new ones (new ones take precedence)
            $updateData['attributes'] = array_merge($existingAttributes, $request['attributes']);
        }

        $cart->update($request['variant_id'], $updateData);

        return $cart->getContent()->toArray();
    }

    public function remove(mixed $root, array $request): array
    {
        $user = auth()->user();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        $cart->remove($request['variant_id']);

        return $cart->getContent()->toArray();
    }

    public function discountCodesUpdate(mixed $root, array $request): array
    {
        $user = auth()->user();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $app = app(Apps::class);
        $company = $user ? LocationContext::shoppingCompany($user) : LocationContext::company();

        $discountCodes = $request['discountCodes'] ?? [];
        $previousConditions = $this->quoteDependentConditions($cart);

        // Clear existing discount conditions
        $cart->removeConditionsByType('discount');

        if (empty($discountCodes)) {
            $this->requoteShipping($cart, $previousConditions);
            $this->recalculateTax($cart);
            $cartService = new CartService($cart);

            return $cartService->getCart();
        }

        $discountService = new DiscountService($app, $company);

        foreach ($discountCodes as $discountCode) {
            try {
                $discount = $discountService->findActiveByCode($discountCode, $user);

                if (! $discount) {
                    throw new ModelNotFoundException('Discount code not found: ' . $discountCode);
                }

                // Validate if discount can be used
                if (! $discount->canBeUsed()) {
                    throw new ModelNotFoundException('Discount code is not valid or has expired: ' . $discountCode);
                }

                // Check usage limits
                if ($discount->isOverUsageLimit()) {
                    throw new ModelNotFoundException('Discount code has reached its usage limit: ' . $discountCode);
                }

                // Check customer usage limit
                if ($user && $discount->is_one_per_customer && $discount->hasBeenUsedBy($user)) {
                    throw new ModelNotFoundException('You have already used this discount code: ' . $discountCode);
                }

                $cartSubtotal = $cart->getSubTotalWithoutConditions(false);

                if (! $discount->meetsMinimumOrderValue($cartSubtotal)) {
                    throw new ModelNotFoundException('Minimum order value of $' . $discount->min_order_value . ' required for discount: ' . $discountCode);
                }

                if ($discount->discountType?->isFreeShipping()) {
                    $cart->condition(ApplyFreeShippingRuleAction::couponMarker($discount));

                    break;
                }

                // Apply the discount as a cart condition
                $discountValue = $discount->is_percentage
                    ? '-' . $discount->value . '%'
                    : '-' . $discount->value;

                $cartCondition = new CartCondition([
                    'name' => $discount->code,
                    'type' => 'discount',
                    'target' => 'subtotal',
                    'value' => $discountValue,
                    'minimum' => $discount->min_order_value ?? 0,
                    'order' => 1,
                    'attributes' => [
                        'discount_code' => $discount->code,
                        'discount_type' => $discount->discountType->name,
                        'max_discount_amount' => $discount->max_discount_amount,
                    ],
                ]);

                // Apply max discount amount if set
                if ($discount->max_discount_amount && $discount->is_percentage) {
                    $potentialDiscount = ($cartSubtotal * $discount->value) / 100;
                    if ($potentialDiscount > $discount->max_discount_amount) {
                        $cartCondition = new CartCondition([
                            'name' => $discount->code,
                            'type' => 'discount',
                            'target' => 'subtotal',
                            'value' => '-' . $discount->max_discount_amount,
                            'minimum' => $discount->min_order_value ?? 0,
                            'order' => 1,
                            'attributes' => [
                                'discount_code' => $discount->code,
                                'discount_type' => $discount->discountType->name,
                                'max_discount_applied' => true,
                            ],
                        ]);
                    }
                }

                $cart->condition($cartCondition);

                // Only apply the first valid discount code
                break;
            } catch (ModelNotFoundException $e) {
                // If we have multiple codes, try the next one
                if (count($discountCodes) === 1) {
                    $this->requoteShipping($cart, $previousConditions);
                    $this->recalculateTax($cart);

                    throw $e;
                }

                continue;
            }
        }

        $this->requoteShipping($cart, $previousConditions);
        $this->recalculateTax($cart);
        $cartService = new CartService($cart);

        return $cartService->getCart();
    }

    public function applyWalletCredit(mixed $root, array $request): array
    {
        $user = auth()->user();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $app = app(Apps::class);
        $tag = $request['tag'] ?? 'default';
        $requestedAmount = isset($request['amount']) ? (float) $request['amount'] : null;

        $wallet = $user->createAppWallet($app, ['name' => $tag]);
        $walletBalance = $wallet->balanceFloat;

        if ($walletBalance <= 0) {
            throw new ValidationException('Insufficient wallet balance');
        }

        // Calculate cart total (after other discounts and shipping)
        $cartTotal = $cart->getTotal();

        if ($cartTotal <= 0) {
            throw new ValidationException('Cart is empty or total is zero');
        }

        // Determine amount to apply
        $walletCreditAmount = $requestedAmount !== null
            ? min($requestedAmount, $walletBalance, $cartTotal)
            : min($walletBalance, $cartTotal);

        if ($walletCreditAmount <= 0) {
            throw new ValidationException('Unable to apply wallet credit');
        }

        // Remove existing wallet credit condition if any
        $cart->removeCartCondition(CartConditionEnum::WALLET_CREDIT->value);

        // Apply wallet credit as a cart condition
        $walletCondition = new CartCondition([
            'name' => CartConditionEnum::WALLET_CREDIT->value,
            'type' => 'wallet',
            'target' => 'total', // Apply to total (after discounts/shipping)
            'value' => '-' . (string) $walletCreditAmount,
            'order' => 999, // Apply last, after all other conditions
            'attributes' => [
                'wallet_tag' => $tag,
                'wallet_balance' => $walletBalance,
                'applied_amount' => $walletCreditAmount,
            ],
        ]);

        $cart->condition($walletCondition);

        $this->recalculateTax($cart);
        $cartService = new CartService($cart);

        return $cartService->getCart();
    }

    public function removeWalletCredit(mixed $root, array $request): array
    {
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $cart->removeCartCondition(CartConditionEnum::WALLET_CREDIT->value);

        $this->recalculateTax($cart);
        $cartService = new CartService($cart);

        return $cartService->getCart();
    }

    public function clear(mixed $root, array $request): bool
    {
        $user = auth()->user();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));
        $cart->clearAllConditions();

        return $cart->clear();
    }

    private function quoteDependentConditions(Cart $cart): array
    {
        return [
            ...$cart->getConditionsByType(CalculateFreeShippingSubtotalAction::DISCOUNT_TYPE)->values()->all(),
            ...array_filter([$cart->getCondition(ShippingConditionEnum::NAME->value)]),
        ];
    }

    private function requoteShipping(Cart $cart, array $previousConditions): void
    {
        try {
            new RequoteCartShippingForShopperAction(
                app: app(Apps::class),
                cart: $cart,
                user: auth()->user(),
                branch: LocationContext::branch(),
            )->execute();
        } catch (Throwable $exception) {
            if (! $this->hasFreeShippingCoupon($cart, $previousConditions)) {
                if (! $exception instanceof ValidationException) {
                    report($exception);
                }

                return;
            }

            $cart->removeConditionsByType(CalculateFreeShippingSubtotalAction::DISCOUNT_TYPE);
            $cart->removeCartCondition(ShippingConditionEnum::NAME->value);

            foreach ($previousConditions as $condition) {
                $cart->condition($condition);
            }

            throw $exception;
        }
    }

    private function hasFreeShippingCoupon(Cart $cart, array $previousConditions): bool
    {
        return ResolveFreeShippingCouponAction::markerIn($cart) !== null
            || array_any($previousConditions, ResolveFreeShippingCouponAction::isMarker(...));
    }

    private function recalculateTax(Cart $cart): void
    {
        new EstimateCartTaxAction($cart, app(Apps::class), auth()->user())->executeFailOpen();
    }
}
