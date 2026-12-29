<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Enums;

enum MeetingDeliveryTargetEnum: string
{
    case PROJECT = 'project';
    case AGENT = 'agent';
    case COMPANY_KNOWLEDGE = 'company_knowledge';
    case ORCHESTRATOR = 'orchestrator';

    /**
     * A project or an agent is one of many; company knowledge and the orchestrator are the company's own.
     */
    public function needsTargetId(): bool
    {
        return $this === self::PROJECT || $this === self::AGENT;
    }

    /**
     * An agent's turn and the orchestrator's routing are model calls, too slow for a request.
     */
    public function isQueued(): bool
    {
        return $this === self::AGENT || $this === self::ORCHESTRATOR;
    }
}
