<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

enum SignalReviewItemStatusEnum: string
{
    case TRIAGE = 'triage';
    case APPROVAL = 'approval';
    case ESCALATION_PENDING = 'escalation_pending';
    case FAILED = 'failed';
    case DISMISSED = 'dismissed';
    case RESOLVED = 'resolved';

    public const array TERMINAL = [self::RESOLVED, self::DISMISSED];

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::RESOLVED, self::DISMISSED => false,
            self::ESCALATION_PENDING => in_array($next, [self::TRIAGE, self::APPROVAL, self::FAILED], true),
            default => in_array($next, [self::FAILED, ...self::TERMINAL, self::ESCALATION_PENDING], true),
        };
    }
}
