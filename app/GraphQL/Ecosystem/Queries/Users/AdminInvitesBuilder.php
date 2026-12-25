<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Users;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Users\Models\AdminInvite;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class AdminInvitesBuilder
{
    /**
     * The row carries the invite hash, and the hash alone is enough to accept the invite.
     */
    public function getAll(mixed $root, array $args): Builder
    {
        $app = app(Apps::class);

        if (! auth()->user()->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can see admin invites.');
        }

        return AdminInvite::query()->fromApp($app)->notDeleted();
    }
}
