<?php

declare(strict_types=1);

namespace Kanvas\Guild\Appointments\Enums;

use Kanvas\Companies\Models\Companies;

enum ConfigurationEnum: string
{
    case NOTIFY_AT_HOUR = 'appointment_reconciliation_notify_hour';

    public const int DEFAULT_NOTIFY_HOUR = 8;
    public const int RESCHEDULE_AFTER_HOURS = 24;

    /**
     * A missed appointment older than this is history: nobody is written to about it.
     */
    public const int FOLLOW_UP_WITHIN_DAYS = 7;

    public static function notifyHour(Companies $company): int
    {
        return (int) ($company->get(self::NOTIFY_AT_HOUR->value) ?? self::DEFAULT_NOTIFY_HOUR);
    }
}
