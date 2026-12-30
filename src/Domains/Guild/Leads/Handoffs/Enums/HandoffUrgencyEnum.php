<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Enums;

/**
 * How soon a person has to resolve a handoff. The windows are ours by default and each company can
 * set its own; a specific timing has no window, its time is the one agreed with the customer.
 */
enum HandoffUrgencyEnum: string
{
    case URGENT = 'urgent';
    case NORMAL = 'normal';
    case SPECIFIC_TIMING = 'specific_timing';

    /** The company (or app) setting that holds this urgency's window, in minutes. */
    public function minutesSetting(): ?string
    {
        return match ($this) {
            self::URGENT => 'handoff_urgent_minutes',
            self::NORMAL => 'handoff_normal_minutes',
            self::SPECIFIC_TIMING => null,
        };
    }

    public function defaultMinutes(): ?int
    {
        return match ($this) {
            self::URGENT => 60,
            self::NORMAL => 240,
            self::SPECIFIC_TIMING => null,
        };
    }
}
