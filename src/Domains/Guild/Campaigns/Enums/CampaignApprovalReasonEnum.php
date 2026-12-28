<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum CampaignApprovalReasonEnum: string
{
    case AUDIENCE_BUILT = 'audience_built';
    case CONTENT_CHANGED = 'content_changed';
    case EDITED = 'edited';

    public function awaitedStatus(): CampaignStatusEnum
    {
        return match ($this) {
            self::AUDIENCE_BUILT, self::EDITED => CampaignStatusEnum::PENDING_APPROVAL,
            self::CONTENT_CHANGED => CampaignStatusEnum::PAUSED,
        };
    }
}
