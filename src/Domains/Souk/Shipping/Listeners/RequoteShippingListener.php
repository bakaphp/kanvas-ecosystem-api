<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Listeners;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Actions\RequoteCartShippingForShopperAction;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Throwable;
use Wearepixel\Cart\Cart;

class RequoteShippingListener
{
    public function handle(array $eventData, Cart $cart): void
    {
        try {
            new RequoteCartShippingForShopperAction(
                app: app(Apps::class),
                cart: $cart,
                user: auth()->user(),
                branch: LocationContext::branch(),
            )->execute();
        } catch (Throwable $exception) {
            if (! $exception instanceof ValidationException) {
                report($exception);
            }

            $cart->removeCartCondition(ShippingConditionEnum::NAME->value);
        }
    }
}
