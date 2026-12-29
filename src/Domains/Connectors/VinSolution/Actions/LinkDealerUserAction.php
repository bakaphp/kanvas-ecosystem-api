<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Notifications\Templates\UserCredentials;
use Kanvas\Users\Actions\FindOrCreateCompanyUserAction;
use Kanvas\Users\Models\Users;

/**
 * Links one VinSolutions dealer user to the Kanvas user with the same email, so leads pulled for
 * them get the right owner. A user it creates gets their username and password by email unless
 * $notify is off: call UserCredentials::ensureTemplate() once before a batch that emails users.
 */
final class LinkDealerUserAction
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly User $vinUser,
    ) {
    }

    /**
     * Null when the VinSolutions user has no Kanvas user and no password was given to create one.
     */
    public function execute(?string $passwordForNewUser, bool $notify = true): ?Users
    {
        $user = new FindOrCreateCompanyUserAction(
            $this->app,
            $this->company,
            trim($this->vinUser->email),
            $this->vinUser->firstName,
            $this->vinUser->lastName
        )->execute($passwordForNewUser);

        if ($user === null) {
            return null;
        }

        $user->set(ConfigurationEnum::getUserKey($this->company, $user), $this->vinUser->id);

        if ($notify && $user->wasRecentlyCreated && $passwordForNewUser !== null) {
            $user->notifyNow(
                new UserCredentials($user, [
                    'app' => $this->app,
                    'company' => $this->company,
                    'subject' => 'Your ' . $this->app->name . ' account',
                ])->setData([
                    'password' => $passwordForNewUser,
                    'company' => $this->company,
                ])
            );
        }

        return $user;
    }
}
