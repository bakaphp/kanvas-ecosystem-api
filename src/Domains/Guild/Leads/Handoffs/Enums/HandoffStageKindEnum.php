<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Enums;

/**
 * What a pipeline stage means. A handoff always ends in one of the two closing kinds.
 */
enum HandoffStageKindEnum: string
{
    case GENERATED = 'generated';
    case ACKNOWLEDGED = 'acknowledged';
    case ACTION_TAKEN = 'action_taken';
    case RESOLVED = 'resolved';
    case CANCELLED = 'cancelled';

    public function closes(): bool
    {
        return $this === self::RESOLVED || $this === self::CANCELLED;
    }

    /**
     * An open handoff only moves forward, and can be closed from anywhere; a closed one stays closed.
     */
    public function canMoveTo(self $next): bool
    {
        if ($this->closes()) {
            return false;
        }

        return $next->closes() || $next->order() > $this->order();
    }

    /** The column that holds when a handoff reached this kind; it is created in the first one. */
    public function timestampColumn(): ?string
    {
        return $this === self::GENERATED ? null : $this->value . '_at';
    }

    private function order(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
