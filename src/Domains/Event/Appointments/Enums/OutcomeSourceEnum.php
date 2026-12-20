<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Enums;

enum OutcomeSourceEnum: string
{
    case VISIT = 'visit';
    case CRM_STATUS = 'crm_status';
}
