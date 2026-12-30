<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Campaigns\Enums\CampaignEventStateEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Models\CampaignEvent;

class PruneCampaignEventsAction
{
    private const int CHUNK_SIZE = 1000;

    public function execute(): int
    {
        $deleted = 0;
        $cutoff = Carbon::now()->subDays(UserCampaignSettingEnum::EVENT_ROWS_RETENTION_DAYS);

        do {
            $chunk = CampaignEvent::query()
                ->where('state', CampaignEventStateEnum::APPLIED->value)
                ->where('created_at', '<=', $cutoff)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE)
                ->delete();
            $deleted += $chunk;
        } while ($chunk === self::CHUNK_SIZE);

        return $deleted;
    }
}
