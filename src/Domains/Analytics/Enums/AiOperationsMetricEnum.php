<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Enums;

enum AiOperationsMetricEnum: string
{
    case LEADS_WORKED = 'LEADS_WORKED';
    case MESSAGES_SENT = 'MESSAGES_SENT';
    case NEW_ENGAGED = 'NEW_ENGAGED';
    case EXISTING_ENGAGED = 'EXISTING_ENGAGED';
    case AI_APPOINTMENTS = 'AI_APPOINTMENTS';
    case HANDOFFS = 'HANDOFFS';
    case ASSISTED_SALES = 'ASSISTED_SALES';
    case TEST_LEADS = 'TEST_LEADS';
}
