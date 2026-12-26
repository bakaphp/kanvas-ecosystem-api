<?php

declare(strict_types=1);

namespace Tests\Souk\Concerns;

use Illuminate\Events\Dispatcher;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\Drivers\NullDriver;

trait BuildsInMemoryCart
{
    protected function inMemoryCart(string $key): Cart
    {
        return new Cart(
            new NullDriver($key),
            new Dispatcher(),
            $key,
            ['format_numbers' => false, 'decimals' => 2, 'round_mode' => 'down'],
        );
    }
}
