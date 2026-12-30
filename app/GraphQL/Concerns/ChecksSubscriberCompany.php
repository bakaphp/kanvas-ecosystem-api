<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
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

        return $user instanceof Users && UsersRepository::worksInCompany($user, $app, $company);
    }
}
