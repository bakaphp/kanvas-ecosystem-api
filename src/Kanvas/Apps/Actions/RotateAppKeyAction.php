<?php

declare(strict_types=1);

namespace Kanvas\Apps\Actions;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Notifications\AppKeyRotatedNotification;

class RotateAppKeyAction
{
    public function __construct(
        private readonly AppKey $appKey,
    ) {
    }

    public function execute(): AppKey
    {
        $this->appKey->client_secret_id = Str::random(128);
        $this->appKey->last_used_date = null;
        $this->appKey->saveOrFail();

        // The new secret is answered once, so an email that cannot be queued must not lose it.
        rescue(fn () => Notification::route('mail', $this->appKey->user->email)->notify(
            new AppKeyRotatedNotification(
                keyName: (string) $this->appKey->name,
                appName: (string) $this->appKey->app->name,
                rotatedAt: now()->utc()->toDateTimeString(),
            )
        ));

        return $this->appKey;
    }
}
