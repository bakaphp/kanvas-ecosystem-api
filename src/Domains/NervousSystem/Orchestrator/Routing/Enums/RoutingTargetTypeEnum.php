<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

enum RoutingTargetTypeEnum: string
{
    case PERSON = 'person';
    case DEAL = 'deal';
    case LEAD = 'lead';
    case ORGANIZATION = 'organization';
    case PROJECT = 'project';
}
