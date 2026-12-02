<?php

declare(strict_types=1);

namespace Kanvas\Users\Enums;

enum UserConfigEnum: string
{
    case USER_INTERACTIONS = 'user-interactions';
    case TWO_FACTOR_AUTH_30_DAYS = 'two_fact_validate_in_thirty';
    case TWO_FACTOR_AUTH_DISABLED = 'two_factor_auth_disabled';
    case USER_NOTIFICATION_COUNT = 'user_notification_count';
    case CALENDAR_LINK = 'calendar';
}
