<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Listeners;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Souk\Shipping\Actions\RequoteCartShippingForShopperAction;
use Wearepixel\Cart\Cart;

class RequoteShippingListener
{
    public function handle(array $eventData, Cart $cart): void
    {
        new RequoteCartShippingForShopperAction(
            app: app(Apps::class),
            cart: $cart,
            user: auth()->user(),
            branch: LocationContext::branch(),
        )->executeOrDropShipping();
    }
}
