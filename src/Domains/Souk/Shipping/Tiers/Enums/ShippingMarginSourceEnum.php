<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Enums;

use Brick\Math\BigDecimal;

enum ShippingMarginSourceEnum: string
{
    case QUOTE = 'quote';
    case BOOKING = 'booking';

    public function stateColumn(): string
    {
        return $this->value . '_margin_state';
    }

    public function exceedsAccepted(BigDecimal $margin, BigDecimal $accepted): bool
    {
        return match ($this) {
            self::QUOTE => ! $margin->isEqualTo($accepted),
            self::BOOKING => $margin->isLessThan($accepted),
        };
    }
}
