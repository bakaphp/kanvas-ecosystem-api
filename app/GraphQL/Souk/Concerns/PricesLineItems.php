<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Concerns;

use Illuminate\Support\Arr;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;

trait PricesLineItems
{
    /**
     * Only an admin sets a price. For anyone else a line already on the order keeps the price it has,
     * and a new one takes the catalog price.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    protected function withAllowedPrices(array $items, Users $user, ?Order $order = null): array
    {
        if ($user->isAdmin()) {
            return $items;
        }

        $currentPrices = $order?->items()->pluck('unit_price_net_amount', 'variant_id') ?? collect();

        return array_map(
            static function (array $item) use ($currentPrices): array {
                $price = $currentPrices->get((int) $item['variant_id']);

                return [...Arr::except($item, 'price'), ...($price === null ? [] : ['price' => (float) $price])];
            },
            $items
        );
    }
}
