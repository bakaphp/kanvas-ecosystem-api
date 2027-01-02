<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Enums\AppEnums;
use Kanvas\Notifications\Actions\EnsureMarketingNotificationTypeAction;
use Kanvas\Notifications\Enums\NotificationChannelEnum;
use Kanvas\Notifications\Models\UsersNotificationsSettings;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;

trait MakesCampaignUsers
{
    private function member(array $user = [], array $profile = []): Users
    {
        $created = Users::factory()->create([
            'email' => 'audience-' . uniqid() . '@example.test',
            'user_active' => 1,
            'banned' => 0,
            ...$user,
        ]);

        UsersAssociatedApps::query()
            ->where('users_id', $created->getId())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->delete();

        new UsersAssociatedApps()->forceFill([
            'users_id' => $created->getId(),
            'apps_id' => $this->tenant->getId(),
            'companies_id' => AppEnums::GLOBAL_COMPANY_ID->getValue(),
            'identify_id' => uniqid(),
            'email' => $created->email,
            'firstname' => 'Audience',
            'displayname' => 'audience-' . uniqid(),
            'user_active' => 1,
            'is_active' => 1,
            'is_deleted' => 0,
            'banned' => 0,
            'is_verified' => 1,
            ...$profile,
        ])->saveOrFail();

        return $created;
    }

    private function muteMarketing(Users $user): void
    {
        $type = new EnsureMarketingNotificationTypeAction($this->tenant)->execute();

        UsersNotificationsSettings::query()->updateOrCreate(
            [
                'users_id' => $user->getId(),
                'apps_id' => $this->tenant->getId(),
                'notifications_types_id' => $type->getId(),
            ],
            [
                'is_enabled' => 0,
                'channels' => [NotificationChannelEnum::MAIL->value],
            ]
        );
    }
}
