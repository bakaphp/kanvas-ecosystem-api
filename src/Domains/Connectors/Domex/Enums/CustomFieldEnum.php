<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Enums;

enum CustomFieldEnum: string
{
    case BOOKING_STATE = 'domex_booking_state';
    case ORDER_KEYS = 'domex_order_keys';
    case TRACKING = 'domex_tracking';
    case TRACKING_UPDATED_AT = 'domex_tracking_updated_at';
}
