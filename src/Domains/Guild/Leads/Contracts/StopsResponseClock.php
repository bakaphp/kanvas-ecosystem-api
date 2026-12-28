<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Contracts;

/**
 * A workflow activity that tells a CRM the lead was answered. It names the custom fields it works with,
 * so a report can read them for many leads at once without knowing the CRM.
 */
interface StopsResponseClock
{
    /**
     * Holds the lead's id in the CRM. A lead without it has no clock there.
     */
    public static function crmLeadField(): string;

    /**
     * Holds when the CRM took the answer.
     */
    public static function clockStoppedField(): string;
}
