<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Actions;

use Kanvas\Notifications\Enums\NotificationChannelEnum;
use Kanvas\Notifications\Models\NotificationTypes;
use Kanvas\Notifications\Models\UsersNotificationsSettings;
use Kanvas\Users\Models\Users;

class DisableNotificationTypeAction
{
    public function __construct(
        private readonly Users $user,
        private readonly NotificationTypes $type,
    ) {
    }

    public function execute(): UsersNotificationsSettings
    {
        $setting = UsersNotificationsSettings::query()->firstOrCreate(
            [
                'users_id' => $this->user->getId(),
                'apps_id' => $this->type->apps_id,
                'notifications_types_id' => $this->type->getId(),
            ],
            ['channels' => [NotificationChannelEnum::MAIL->value], 'is_enabled' => 0]
        );

        $setting->is_enabled = 0;
        $setting->save();

        return $setting;
    }
}
