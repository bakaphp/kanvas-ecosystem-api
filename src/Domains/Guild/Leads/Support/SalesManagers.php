<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Support;

use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Users\Models\Users;

/**
 * Who runs the sales desk: they may act on any lead or customer of the company, not only their own.
 */
final class SalesManagers
{
    private const array ROLES = [
        RolesEnums::MANAGER->value,
        RolesEnums::MANAGER_SINGULAR->value,
        NotifyLeadStakeholdersService::MANAGER_ROLE,
    ];

    public static function includes(Users $user): bool
    {
        return $user->isAdmin() || $user->isAn(...self::ROLES);
    }
}
