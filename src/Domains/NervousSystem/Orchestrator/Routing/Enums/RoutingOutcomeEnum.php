<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

/**
 * APPROVAL suggests a destination; TRIAGE requires selection. Legacy FORWARD decisions
 * are also suggestions. No outcome authorizes delivery.
 */
enum RoutingOutcomeEnum: string
{
    case FORWARD = 'forward';
    case APPROVAL = 'approval';
    case TRIAGE = 'triage';
}
