<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Enums;

use Kanvas\Companies\Models\Companies;

/**
 * Company settings. Reconciliation decides no-shows, and what follows one writes to people, so a
 * company opts in.
 */
enum ConfigurationEnum: string
{
    case ENABLED = 'appointment_reconciliation';
    case WRITE_BACK = 'appointment_reconciliation_write_back';

    public const int UNRECONCILABLE_AFTER_HOURS = 48;

    /**
     * Only appointments whose day ended this recently are decided: one from before a company opted in
     * is history.
     */
    public const int RECONCILE_WITHIN_DAYS = 3;

    public static function isEnabled(Companies $company): bool
    {
        return (bool) $company->get(self::ENABLED->value);
    }

    public static function writesBack(Companies $company): bool
    {
        return (bool) ($company->get(self::WRITE_BACK->value) ?? true);
    }
}
