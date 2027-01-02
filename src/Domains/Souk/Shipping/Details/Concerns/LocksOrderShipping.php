<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Orders\Models\Order;

trait LocksOrderShipping
{
    protected function whileOrderIsLocked(Order $order, Closure $callback): mixed
    {
        $connection = DB::connection('commerce');

        return $connection->transaction(function () use ($connection, $order, $callback): mixed {
            $connection->table('orders')->where('id', $order->getId())->lockForUpdate()->first(['id']);

            return $callback();
        });
    }
}
