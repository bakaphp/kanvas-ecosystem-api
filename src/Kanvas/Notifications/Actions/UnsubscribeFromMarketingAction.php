<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;
use Kanvas\Notifications\Support\UnsubscribeToken;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;

class UnsubscribeFromMarketingAction
{
    public function __construct(
        private readonly string $token,
    ) {
    }

    public function execute(): bool
    {
        $target = UnsubscribeToken::parse($this->token);

        if ($target === null) {
            return false;
        }

        $user = Users::query()->find($target['usersId']);
        $app = Apps::query()->where('is_deleted', 0)->find($target['appsId']);

        if ($user === null || $app === null) {
            return false;
        }

        $hasProfile = UsersAssociatedApps::query()
            ->where('users_id', $user->getId())
            ->where('apps_id', $app->getId())
            ->where('companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->exists();

        if (! $hasProfile) {
            return false;
        }

        new DisableNotificationTypeAction(
            $user,
            new EnsureMarketingNotificationTypeAction($app)->execute()
        )->execute();

        return true;
    }
}
