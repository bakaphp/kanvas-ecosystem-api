<?php

declare(strict_types=1);

namespace Kanvas\Souk\Cart\Services;

use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Cart\Drivers\RedisCartDriver;
use Wearepixel\Cart\Cart;

class CustomCart extends Cart
{
    /**
     * The cart is a singleton in a long-running worker, so the app and the user are read on every
     * call: a driver kept from an earlier request would serve another tenant's cart.
     */
    public function session(string|int $sessionId): self
    {
        $this->driver = new RedisCartDriver(
            sessionKey: (string) $sessionId,
            app: app(Apps::class),
            user: auth()->user(),
            syncToDatabase: (bool) ($this->config['sync_to_database'] ?? true),
        );

        return $this;
    }
}
