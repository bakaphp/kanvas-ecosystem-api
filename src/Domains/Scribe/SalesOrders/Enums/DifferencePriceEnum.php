<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Enums;

/**
 * Which price a customer PO's line is billed at once its price difference is settled.
 */
enum DifferencePriceEnum: string
{
    case CUSTOMER = 'customer';
    case OURS = 'ours';

    public function resolution(): string
    {
        return match ($this) {
            self::CUSTOMER => 'Billed at the customer\'s price',
            self::OURS => 'Billed at our price',
        };
    }
}
