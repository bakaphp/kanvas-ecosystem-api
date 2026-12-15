<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Enums;

/**
 * The four situations a person's AI settings have dealer defaults for. Closed splits in two because
 * the lead types already carry separate sold and not-sold follow-up defaults.
 */
enum LeadContextEnum: string
{
    case NO_LEAD = 'no_lead';
    case OPEN = 'open';
    case CLOSED_SOLD = 'closed_sold';
    case CLOSED_NOT_SOLD = 'closed_not_sold';

    public function label(): string
    {
        return match ($this) {
            self::NO_LEAD => 'no lead',
            self::OPEN => 'an open lead',
            self::CLOSED_SOLD => 'a sold lead',
            self::CLOSED_NOT_SOLD => 'a closed lead',
        };
    }

    public function isClosed(): bool
    {
        return $this === self::CLOSED_SOLD || $this === self::CLOSED_NOT_SOLD;
    }
}
