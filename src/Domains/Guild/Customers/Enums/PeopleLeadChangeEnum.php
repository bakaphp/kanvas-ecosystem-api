<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Enums;

use Kanvas\Guild\Leads\Models\Lead;

/**
 * The lead changes that can move which lead is a person's current one. A stage change, or a status
 * change that leaves the lead open (or closed), is not one of them.
 */
enum PeopleLeadChangeEnum: string
{
    case CREATED = 'created';
    case CLOSED = 'closed';
    case REOPENED = 'reopened';
    case DUPLICATE = 'duplicate';
    case REMOVED = 'removed';
    case REASSIGNED = 'reassigned';

    /**
     * Read inside the `updated` hook, while the lead still holds its original values.
     */
    public static function fromUpdatedLead(Lead $lead): ?self
    {
        if ($lead->wasChanged('people_id')) {
            return self::REASSIGNED;
        }

        if ($lead->wasChanged('is_deleted')) {
            return $lead->is_deleted ? self::REMOVED : self::REOPENED;
        }

        if (! $lead->wasChanged('leads_status_id')) {
            return null;
        }

        if ($lead->isDuplicate()) {
            return self::DUPLICATE;
        }

        $isOpen = $lead->hasOpenLeadStatus();
        $wasOpen = $lead->isOpenLeadStatusId((int) $lead->getOriginal('leads_status_id'));

        return match (true) {
            $isOpen === $wasOpen => null,
            $isOpen => self::REOPENED,
            default => self::CLOSED,
        };
    }
}
