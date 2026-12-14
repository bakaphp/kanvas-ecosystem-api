<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Actions;

use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
use Kanvas\Scribe\SalesOrders\Enums\DifferenceSourceEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;

/**
 * Records how one difference found in a check of the order was clarified with the customer
 * (ResolveSalesOrderDifferencesAction, for the one key).
 */
class ResolveSalesOrderDifferenceAction
{
    public function __construct(
        protected readonly SalesOrder $order,
        protected readonly string $key,
        protected readonly ?string $resolution,
        protected readonly DifferenceSourceEnum $source = DifferenceSourceEnum::REVIEW,
        protected readonly ?DifferencePriceEnum $price = null,
    ) {
    }

    public function execute(): SalesOrder
    {
        return new ResolveSalesOrderDifferencesAction(
            order: $this->order,
            keys: [$this->key],
            resolution: $this->resolution,
            source: $this->source,
            price: $this->price,
        )->execute();
    }
}
