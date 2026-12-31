<?php

declare(strict_types=1);

namespace Kanvas\Apps\Actions;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Notifications\AppKeyExpiringNotification;
use Throwable;

class AlertAppKeyExpiringAction
{
    public const int FIRST_NOTICE_DAYS = 7;
    public const int LAST_NOTICE_DAYS = 1;

    public function __construct(
        private readonly AppKey $appKey,
    ) {
    }

    public function execute(): int
    {
        $daysLeft = (int) now()->startOfDay()->diffInDays(Carbon::parse($this->appKey->expires_at)->startOfDay());
        $notice = $daysLeft <= self::LAST_NOTICE_DAYS ? self::LAST_NOTICE_DAYS : self::FIRST_NOTICE_DAYS;
        $sent = 0;

        foreach ($this->recipients() as $recipient) {
            $sent += (int) $this->tell($recipient, $notice, $daysLeft);
        }

        return $sent;
    }

    private function tell(string $recipient, int $notice, int $daysLeft): bool
    {
        $told = implode(':', [
            'app-key-expiring',
            $this->appKey->client_id,
            sha1($this->appKey->expires_at . $recipient),
            $notice,
        ]);

        if (! Cache::add($told, true, now()->addDays(self::FIRST_NOTICE_DAYS + 1))) {
            return false;
        }

        try {
            Notification::route('mail', $recipient)->notify(
                new AppKeyExpiringNotification(
                    keyName: (string) $this->appKey->name,
                    clientId: $this->appKey->client_id,
                    appId: (int) $this->appKey->apps_id,
                    appName: (string) $this->appKey->app->name,
                    expiresAt: (string) $this->appKey->expires_at,
                    daysLeft: $daysLeft,
                )
            );
        } catch (Throwable $e) {
            Cache::forget($told);
            report($e);

            return false;
        }

        return true;
    }

    private function recipients(): array
    {
        $emails = [
            ...Str::emailList($this->appKey->user?->email),
            ...Str::emailList(config('kanvas.capability_gap.alert_emails', '')),
        ];

        return array_values(array_unique(array_map(mb_strtolower(...), $emails)));
    }
}
