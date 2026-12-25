<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\Enums;

enum BookingStateEnum: string
{
    case PENDING = 'pending';
    case BOOKED = 'booked';
    case MANUAL_REVIEW = 'manual_review';
}
