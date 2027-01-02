<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

final class CampaignPace
{
    private readonly int $ratePerMinute;
    private readonly int $dailyCap;
    private readonly string $minuteKey;
    private readonly string $dayKey;

    public function __construct(AppInterface $app)
    {
        $settings = new UserCampaignSettings($app);
        $this->ratePerMinute = $settings->ratePerMinute();
        $this->dailyCap = $settings->dailyCap();
        $this->minuteKey = 'campaign-pace:minute:' . $app->getId() . ':' . now()->format('YmdHi');
        $this->dayKey = 'campaign-pace:day:' . $app->getId() . ':' . now()->toDateString();
    }

    public function grant(int $wanted): int
    {
        $allowedByMinute = $this->reserve(
            $this->minuteKey,
            $wanted,
            $this->ratePerMinute,
            120
        );

        if ($this->dailyCap === 0) {
            return $allowedByMinute;
        }

        $allowedByDay = $this->reserve(
            $this->dayKey,
            $allowedByMinute,
            $this->dailyCap,
            172800
        );
        $this->refundMinute($allowedByMinute - $allowedByDay);

        return $allowedByDay;
    }

    public function refund(int $unused): void
    {
        if ($unused <= 0) {
            return;
        }

        $this->refundMinute($unused);

        if ($this->dailyCap > 0) {
            Cache::decrement($this->dayKey, $unused);
        }
    }

    public function nextWindow(): Carbon
    {
        if ($this->dailyCap > 0 && $this->usedToday() >= $this->dailyCap) {
            return now()->addDay()->startOfDay()->addSeconds(random_int(5, 60));
        }

        return now()->addMinute()->startOfMinute()->addSeconds(random_int(1, 5));
    }

    public function usedToday(): int
    {
        return (int) Cache::get($this->dayKey, 0);
    }

    private function reserve(
        string $key,
        int $wanted,
        int $limit,
        int $ttlSeconds
    ): int {
        if ($wanted <= 0) {
            return 0;
        }

        Cache::add($key, 0, $ttlSeconds);
        $used = (int) Cache::increment($key, $wanted);
        $over = min($wanted, max(0, $used - $limit));

        if ($over > 0) {
            Cache::decrement($key, $over);
        }

        return $wanted - $over;
    }

    private function refundMinute(int $unused): void
    {
        if ($unused > 0) {
            Cache::decrement($this->minuteKey, $unused);
        }
    }
}
