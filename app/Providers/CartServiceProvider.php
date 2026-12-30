<?php

declare(strict_types=1);

namespace App\Providers;

use Kanvas\Souk\Cart\Services\CustomCart;
use Override;
use Wearepixel\Cart\CartServiceProvider as CartCartServiceProvider;
use Wearepixel\Cart\Drivers\NullDriver;

class CartServiceProvider extends CartCartServiceProvider
{
    #[Override]
    public function register(): void
    {
        // Every caller picks its cart with session(), which swaps this empty driver for the real one.
        $this->app->singleton('cart', fn ($app) => new CustomCart(
            new NullDriver('cart'),
            $app['events'],
            'cart',
            config('cart'),
        ));
    }
}
