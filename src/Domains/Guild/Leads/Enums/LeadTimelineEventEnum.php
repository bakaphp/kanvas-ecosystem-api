<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Enums;

enum LeadTimelineEventEnum: string
{
    case OPENED = 'lead.opened';
    case CLOSED = 'lead.closed';
    case REOPENED = 'lead.reopened';

    public function label(): string
    {
        return match ($this) {
            self::OPENED => 'Lead opened',
            self::CLOSED => 'Lead closed',
            self::REOPENED => 'Lead reopened',
        };
    }

    public function slugSuffix(): string
    {
        return match ($this) {
            self::OPENED => 'opened',
            self::CLOSED => 'closed',
            self::REOPENED => 'reopened',
        };
    }
}
