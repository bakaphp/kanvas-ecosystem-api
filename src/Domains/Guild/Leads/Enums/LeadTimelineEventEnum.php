<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Enums;

enum LeadTimelineEventEnum: string
{
    case OPENED = 'lead.opened';
    case CLOSED = 'lead.closed';
    case REOPENED = 'lead.reopened';
    case HELD = 'lead.held';
    case PROMOTED = 'lead.promoted';
    case SETTINGS_RESET = 'lead.settings_reset';

    public function label(): string
    {
        return match ($this) {
            self::OPENED => 'Lead opened',
            self::CLOSED => 'Lead closed',
            self::REOPENED => 'Lead reopened',
            self::HELD => 'Lead held',
            self::PROMOTED => 'Became the current lead',
            self::SETTINGS_RESET => 'AI settings reset to defaults',
        };
    }

    /**
     * Opening, holding and promoting happen once per lead; the rest can repeat.
     */
    public function happensOnce(): bool
    {
        return in_array($this, [
            self::OPENED,
            self::HELD,
            self::PROMOTED,
        ], true);
    }
}
