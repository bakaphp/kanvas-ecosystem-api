<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum CampaignEventStateEnum: string
{
    case PENDING = 'pending';
    case APPLIED = 'applied';
}
