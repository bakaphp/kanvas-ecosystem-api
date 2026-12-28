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
 * "Is this person the company's owner or one of its admins" — the authority both the approver
 * self-assign override and approval-policy edits are gated on.
 *
 * Membership is checked before the role: `isAdmin()` reads Bouncer state that is app-scoped, so on its
 * own it would let an admin of one company act on another company's approvals.
 */
class CompanyAuthorityService
{
    public const string OWNER = 'owner';
    public const string ADMIN = 'admin';
    public const string MANAGER = 'manager';

    public static function authorityOf(Companies $company, Users $user): ?string
    {
        if ($company->isOwner($user)) {
            return self::OWNER;
        }

        return self::isCompanyMember($company, $user) && $user->isAdmin() ? self::ADMIN : null;
    }

    private static function isCompanyMember(Companies $company, Users $user): bool
    {
        // belongsToCompany throws rather than returning false for a non-member.
        try {
            return (bool) UsersRepository::belongsToCompany($user, $company);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function assertOwnerOrAdmin(Companies $company, Users $user, string $doingWhat): string
    {
        $authority = self::authorityOf($company, $user);

        if ($authority === null) {
            throw new AuthorizationException("Only the company's owner or an admin can {$doingWhat}.");
        }

        return $authority;
    }

    /**
     * @throws AuthorizationException
     */
    public static function assertOwnerAdminOrManager(Companies $company, Users $user, string $doingWhat): string
    {
        $authority = self::authorityOf($company, $user);
        if ($authority !== null) {
            return $authority;
        }

        if (self::isCompanyMember($company, $user)
            && $user->isAn(RolesEnums::MANAGER->value, RolesEnums::MANAGER_SINGULAR->value)) {
            return self::MANAGER;
        }

        throw new AuthorizationException("Only the company's owner, an admin or a manager can {$doingWhat}.");
    }
}
