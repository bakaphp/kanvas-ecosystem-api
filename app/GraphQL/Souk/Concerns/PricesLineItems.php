<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Concerns;

use Illuminate\Support\Arr;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Users\Models\Users;

trait PricesLineItems
{
    /**
     * Only an admin sets a price. For anyone else a line already on the order keeps the price it has,
     * and a new one takes the catalog price. A variant can be on the order twice at different prices, so
     * the price sent back tells which of its lines this is.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    protected function withAllowedPrices(array $items, Users $user, ?Order $order = null): array
    {
        if ($user->isAdmin()) {
            return $items;
        }

        $currentPrices = $order?->items()->orderBy('id')->get(['variant_id', 'unit_price_net_amount'])->toBase()
            ->mapToGroups(fn (OrderItem $line): array => [$line->variant_id => (float) $line->unit_price_net_amount])
            ?? collect();

        return array_map(
            static function (array $item) use ($currentPrices): array {
                $prices = $currentPrices->get((int) $item['variant_id'], collect());
                $sent = isset($item['price']) ? (float) $item['price'] : null;
                $price = $sent !== null && $prices->contains($sent) ? $sent : $prices->first();

                return [...Arr::except($item, 'price'), ...($price === null ? [] : ['price' => $price])];
            },
            $items
        );
    }
}
