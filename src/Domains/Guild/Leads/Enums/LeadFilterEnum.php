<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Enums;

use Kanvas\Apps\Models\Apps;

enum LeadFilterEnum: string
{
    case FITTER_BY_USER = 'FITTER_BY_USER';
    case FILTER_BY_BRANCH = 'FILTER_BY_BRANCH';
    case FILTER_BY_AGENTS = 'FILTER_BY_AGENTS';
    case FILTER_BY_SPONSOR = 'FILTER_BY_SPONSOR';
    case FILTER_BY_OWNER_AGENTS = 'FILTER_BY_OWNER_AGENTS';
    case FILTER_EXCLUDE_LEAD_TYPE = 'FILTER_EXCLUDE_LEAD_TYPE';

    /**
     * Whether the app shows each user only some leads (their own, their branch's, their agents').
     * Excluding a lead type hides it from everyone, so it narrows no one in particular.
     */
    public static function narrowsLeadsPerUser(Apps $app): bool
    {
        $perUser = [
            self::FITTER_BY_USER,
            self::FILTER_BY_BRANCH,
            self::FILTER_BY_AGENTS,
            self::FILTER_BY_SPONSOR,
            self::FILTER_BY_OWNER_AGENTS,
        ];

        foreach ($perUser as $filter) {
            if ($app->get($filter->value)) {
                return true;
            }
        }

        return false;
    }
}
