<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Approvals\Services\CompanyAuthorityService;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\Users;

/**
 * The custom fields of a company or a user are its settings, which connectors read. On any other record they
 * stay open to the company's members.
 */
trait ProtectsSettings
{
    protected function assertMayChangeSettings(Model $entity): void
    {
        $user = auth()->user();

        if ($entity instanceof Companies) {
            CompanyAuthorityService::assertOwnerAdminOrManager($entity, $user, 'change its settings');
        }

        if (! $entity instanceof Users || $entity->getId() === $user->getId()) {
            return;
        }

        if (! $user->isAdmin()) {
            throw new AuthorizationException('Only an admin can change the settings of another user.');
        }

        $app = app(Apps::class);

        if ($entity->isOwnerOf($app) && ! $user->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can change the settings of an owner.');
        }
    }
}
