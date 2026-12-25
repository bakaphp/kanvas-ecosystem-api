<?php

declare(strict_types=1);

namespace Kanvas\AccessControlList\Support;

use Baka\Contracts\AppInterface;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

/**
 * Roles are app-wide, so an admin of one company would otherwise change roles for every company in
 * the app: only an owner of the app may grant or remove the Owner role, touch the roles of a user who
 * is an owner, or change what a system role (Owner, Admin, Users...) is allowed to do.
 */
final class RoleChangeGuard
{
    /** These read every company in the app, which an admin of one company does not. */
    private const array APP_WIDE_PERMISSIONS = ['view-all-orders', 'view-all-user-profile'];

    public static function assertCanChange(
        Users $actor,
        Users $target,
        string $roleName,
        AppInterface $app
    ): void {
        self::assertCanGrant($actor, $roleName, $app);

        if ($target->isOwnerOf($app) && ! $actor->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can change owner roles.');
        }
    }

    public static function assertCanGrant(Users $actor, string $roleName, AppInterface $app): void
    {
        if ($roleName === RolesEnums::OWNER->value && ! $actor->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can change owner roles.');
        }
    }

    public static function assertCanGrantPermission(
        Users $actor,
        Users $target,
        string $permission,
        AppInterface $app
    ): void {
        self::assertCanRemovePermission($actor, $target, $app);

        if (
            in_array($permission, self::APP_WIDE_PERMISSIONS, true)
            && ! $actor->isOwnerOf($app)
            && ! $actor->can($permission)
        ) {
            throw new AuthorizationException('You can only give this permission if you have it yourself.');
        }
    }

    public static function assertCanRemovePermission(Users $actor, Users $target, AppInterface $app): void
    {
        if ($target->isOwnerOf($app) && ! $actor->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can change the permissions of an owner.');
        }
    }

    public static function assertCanEditRole(Users $actor, string $roleName, AppInterface $app): void
    {
        if (RolesEnums::isEnumValue($roleName) && ! $actor->isOwnerOf($app)) {
            throw new AuthorizationException('Only an owner of this app can change a system role.');
        }
    }
}
