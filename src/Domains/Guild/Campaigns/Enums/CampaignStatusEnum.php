<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum CampaignStatusEnum: string
{
    case SCHEDULED = 'scheduled';
    case SENDING = 'sending';
    case SENT = 'sent';
    case FAILED = 'failed';
    case BUILDING = 'building';
    case PENDING_APPROVAL = 'pending_approval';
    case PAUSED = 'paused';
    case CANCELLED = 'cancelled';
}
