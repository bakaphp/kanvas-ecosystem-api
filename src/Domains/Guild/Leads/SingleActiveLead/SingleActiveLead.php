<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * One current lead per person, with AI Mode and Follow-Up owned by the person. Some apps legitimately
 * work several leads per customer at once, so this is a switch: a company's own value wins, then the
 * app's, and off leaves every lead with its own settings as before.
 */
final class SingleActiveLead
{
    /**
     * A lead closed longer ago than this no longer speaks for the person: they are back to no lead.
     * The same window SalesAssist uses to stop adopting a CRM's old closed leads.
     */
    public const int CLOSED_LEAD_WINDOW_DAYS = 30;

    public static function isEnabledFor(People|Lead $entity): bool
    {
        return self::isEnabled($entity->company, $entity->app);
    }

    public static function isEnabled(?CompanyInterface $company, ?AppInterface $app): bool
    {
        $key = ConfigurationEnum::SINGLE_ACTIVE_LEAD->value;
        $value = $company?->get($key) ?? $app?->get($key);

        return filter_var($value ?? false, FILTER_VALIDATE_BOOL);
    }
}
