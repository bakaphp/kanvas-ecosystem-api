<?php

declare(strict_types=1);

namespace Kanvas\Event\Passes\Enums;

enum BookingStatusEnum: string
{
    case BOOKED = 'booked';
    case ADMITTED = 'admitted';
}
