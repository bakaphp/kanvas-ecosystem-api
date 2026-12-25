<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Nuwave\Lighthouse\Subscriptions\Subscriber;

trait ChecksSubscriberCompany
{
    protected function subscriberSeesCompany(
        Subscriber $subscriber,
        ?Apps $app,
        ?Companies $company
    ): bool {
        $user = $subscriber->context->user();

        if (! $user instanceof Users || $app === null || $company === null) {
            return false;
        }

        if ($user->isOwnerOf($app)) {
            return true;
        }

        try {
            UsersRepository::belongsToThisApp($user, $app, $company);
        } catch (ModelNotFoundException) {
            return false;
        }

        return true;
    }
}
