<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

/**
 * What a signal can be routed to. Case order is the tie-break when several records matched and the
 * classifier couldn't pick: an open deal is the latest stage of a customer conversation, then an open
 * lead, their organization the fallback, a project last.
 */
enum RoutingTargetTypeEnum: string
{
    case DEAL = 'deal';
    case LEAD = 'lead';
    case ORGANIZATION = 'organization';
    case PROJECT = 'project';
}
