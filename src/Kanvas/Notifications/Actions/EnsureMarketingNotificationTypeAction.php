<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Facades\Cache;
use Kanvas\Notifications\Enums\NotificationTypesEnum;
use Kanvas\Notifications\Models\NotificationTypes;

class EnsureMarketingNotificationTypeAction
{
    private const int DEPRECATED_SYSTEM_MODULE_ID = 1;
    private const int LOCK_SECONDS = 10;
    private const int LOCK_WAIT_SECONDS = 5;

    public function __construct(
        private readonly AppInterface $app,
    ) {
    }

    public function find(): ?NotificationTypes
    {
        return NotificationTypes::query()
            ->fromApp($this->app->getId())
            ->where('name', NotificationTypesEnum::MARKETING->value)
            ->notDeleted()
            ->first();
    }

    public function execute(): NotificationTypes
    {
        return Cache::lock('marketing-notification-type:' . $this->app->getId(), self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, fn (): NotificationTypes => $this->findOrCreate());
    }

    private function findOrCreate(): NotificationTypes
    {
        $name = NotificationTypesEnum::MARKETING->value;

        return NotificationTypes::query()->firstOrCreate(
            [
                'apps_id' => $this->app->getId(),
                'name' => $name,
                'is_deleted' => 0,
            ],
            [
                'key' => $name,
                'description' => 'Marketing and campaign email',
                'system_modules_id' => self::DEPRECATED_SYSTEM_MODULE_ID,
                'parent_id' => 0,
                'is_published' => 1,
            ]
        );
    }
}
