<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum CampaignEffectEventEnum: string
{
    case FAILED = 'failed';
    case COMPLAINED = 'complained';
    case UNSUBSCRIBED = 'unsubscribed';
}
