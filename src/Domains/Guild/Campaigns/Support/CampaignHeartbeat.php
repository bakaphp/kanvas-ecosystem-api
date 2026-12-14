<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Campaigns\Models\Campaign;

final class CampaignHeartbeat
{
    private const int BEAT_SECONDS = 180;

    public static function beat(Campaign $campaign): void
    {
        Cache::put(self::key($campaign), 1, self::BEAT_SECONDS);
    }

    public static function deferUntil(Campaign $campaign, Carbon $until): void
    {
        Cache::put(self::key($campaign), 1, max(1, (int) now()->diffInSeconds($until, false)) + self::BEAT_SECONDS);
    }

    public static function stop(Campaign $campaign): void
    {
        Cache::forget(self::key($campaign));
    }

    public static function isRunning(Campaign $campaign): bool
    {
        return Cache::has(self::key($campaign));
    }

    private static function key(Campaign $campaign): string
    {
        return 'campaign-heartbeat:' . $campaign->getId();
    }
}
