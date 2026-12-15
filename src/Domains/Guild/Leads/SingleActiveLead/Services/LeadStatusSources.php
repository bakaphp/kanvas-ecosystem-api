<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Services;

use Baka\Support\AllowedClass;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\SingleActiveLead\Contracts\LeadStatusSource;

final class LeadStatusSources
{
    public static function for(Lead $lead): ?LeadStatusSource
    {
        foreach ((array) config('guild.lead_status_sources', []) as $class) {
            $resolved = AllowedClass::resolve($class, LeadStatusSource::class);

            if ($resolved === null) {
                continue;
            }

            $source = new $resolved();

            if ($source->manages($lead)) {
                return $source;
            }
        }

        return null;
    }
}
