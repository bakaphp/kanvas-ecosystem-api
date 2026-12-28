<?php

declare(strict_types=1);

namespace Kanvas\Approvals\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Throwable;

/**
 * Bouncer roles are app-scoped, so membership must be checked before granting role-based access.
 * Only owners and admins can edit approval policies or override approver assignment.
 */
class CompanyAuthorityService
{
    public const string OWNER = 'owner';
    public const string ADMIN = 'admin';
    private const string CHANGE_SETTINGS = 'change its settings';

    public static function authorityOf(Companies $company, Users $user): ?string
    {
        return self::resolveAuthority($company, $user, allowManager: false);
    }

    private static function resolveAuthority(Companies $company, Users $user, bool $allowManager): ?string
    {
        if ($company->isOwner($user)) {
            return self::OWNER;
        }

        // belongsToCompany throws rather than returning false for a non-member, and a stranger has to
        // come back as "no authority", not as a bare ModelNotFoundException out of an authorization check.
        try {
            if (! UsersRepository::belongsToCompany($user, $company)) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        if ($user->isAdmin()) {
            return self::ADMIN;
        }

        if ($allowManager && $user->isAn(RolesEnums::MANAGER->value, RolesEnums::MANAGER_SINGULAR->value)) {
            return 'manager';
        }

        return null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function assertOwnerOrAdmin(Companies $company, ?Users $user, string $doingWhat): string
    {
        // ProtectsSettings shares this assertion with policy edits. Only its exact operation admits managers.
        $settings = $doingWhat === self::CHANGE_SETTINGS;
        $authority = $user === null ? null : self::resolveAuthority($company, $user, allowManager: $settings);

        if ($authority === null) {
            $roles = $settings ? 'owner, an admin or a manager' : 'owner or an admin';
            throw new AuthorizationException("Only the company's {$roles} can {$doingWhat}.");
        }

        return $authority;
    }
}
