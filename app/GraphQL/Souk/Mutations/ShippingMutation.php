<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations;

use App\GraphQL\Concerns\ResolvesShippingContext;
use Kanvas\Enums\AppEnums;
use Kanvas\Souk\Cart\Services\CartService;
use Kanvas\Souk\Shipping\Actions\ApplyShippingQuoteToCartAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Tiers\Actions\ApplyShippingTierToCartAction;
use Kanvas\Souk\Taxes\Actions\EstimateCartTaxAction;

class ShippingMutation
{
    use ResolvesShippingContext;

    public function apply(mixed $root, array $request): array
    {
        $context = $this->shippingContext();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        new ApplyShippingQuoteToCartAction(
            app: $context->app,
            company: $context->company,
            region: $context->region,
            cart: $cart,
            provider: $request['provider'],
            service: $request['service'],
            destination: ShippingDestination::forInput($request['destination']),
        )->execute();

        new EstimateCartTaxAction($cart, $context->app, auth()->user())->executeFailOpen();

        return new CartService($cart)->getCart();
    }

    public function applyTier(mixed $root, array $request): array
    {
        $context = $this->shippingContext();
        $cart = app('cart')->session(app(AppEnums::KANVAS_IDENTIFIER->getValue()));

        new ApplyShippingTierToCartAction(
            app: $context->app,
            company: $context->company,
            region: $context->region,
            cart: $cart,
            tier: strtolower($request['tier']),
            destination: ShippingDestination::forInput($request['destination']),
        )->execute();

        new EstimateCartTaxAction($cart, $context->app, auth()->user())->executeFailOpen();

        return new CartService($cart)->getCart();
    }
}
