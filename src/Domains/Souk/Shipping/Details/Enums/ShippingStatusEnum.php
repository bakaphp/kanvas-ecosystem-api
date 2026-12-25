<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Enums;

enum ShippingStatusEnum: string
{
    case PENDING = 'pending';
    case BOOKING = 'booking';
    case BOOKED = 'booked';
    case IN_TRANSIT = 'in_transit';
    case OUT_FOR_DELIVERY = 'out_for_delivery';
    case DELIVERED = 'delivered';
    case EXCEPTION = 'exception';
    case RETURNED = 'returned';
    case CANCELLED = 'cancelled';

    public function isFinal(): bool
    {
        return $this === self::DELIVERED || $this === self::RETURNED;
    }
}
