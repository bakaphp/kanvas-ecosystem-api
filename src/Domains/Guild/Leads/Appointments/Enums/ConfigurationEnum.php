<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Appointments\Enums;

use Kanvas\Companies\Models\Companies;

/**
 * Company settings. Reconciliation emails the owner and has the agent write to the customer, so a
 * company opts in; the rows are written for every company either way.
 */
enum ConfigurationEnum: string
{
    case ENABLED = 'lead_appointment_reconciliation';
    case WRITE_BACK = 'lead_appointment_reconciliation_write_back';
    case NOTIFY_AT_HOUR = 'lead_appointment_reconciliation_notify_hour';

    public const int DEFAULT_NOTIFY_HOUR = 8;
    public const int RESCHEDULE_AFTER_HOURS = 24;
    public const int UNRECONCILABLE_AFTER_HOURS = 48;

    public static function isEnabled(Companies $company): bool
    {
        return (bool) $company->get(self::ENABLED->value);
    }

    public static function writesBack(Companies $company): bool
    {
        return (bool) ($company->get(self::WRITE_BACK->value) ?? true);
    }

    public static function notifyHour(Companies $company): int
    {
        return (int) ($company->get(self::NOTIFY_AT_HOUR->value) ?? self::DEFAULT_NOTIFY_HOUR);
    }
}
