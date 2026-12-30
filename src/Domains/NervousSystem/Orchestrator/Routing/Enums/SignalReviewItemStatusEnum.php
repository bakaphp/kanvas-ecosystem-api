<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

enum SignalReviewItemStatusEnum: string
{
    case PENDING = 'escalation_pending';
    case APPROVAL = 'approval';
    case TRIAGE = 'triage';
    case RESOLVED = 'resolved';

    public function actionable(): bool
    {
        return $this === self::APPROVAL || $this === self::TRIAGE;
    }
}
