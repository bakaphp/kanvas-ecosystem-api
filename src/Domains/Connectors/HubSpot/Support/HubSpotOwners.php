<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Support\Str;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Users\Models\UserConfig;

/**
 * HubSpot owner ↔ Kanvas user, both ways: a user pinned to the owner (ConfigurationEnum::OWNER_PIN)
 * first, else the email match MirrorHubSpotOwnersAction keeps on the company.
 */
final class HubSpotOwners
{
    public static function ownerForUser(Companies $company, ?int $userId): ?string
    {
        if ($userId === null || $userId === 0) {
            return null;
        }

        $pinned = Str::trimToNull((string) UserConfig::query()
            ->where('users_id', $userId)
            ->where('name', self::pinKey($company))
            ->first()
            ?->value);

        if ($pinned !== null) {
            return $pinned;
        }

        $ownerId = array_search($userId, ConfigurationEnum::OWNERS->idMap($company), true);

        return $ownerId === false ? null : (string) $ownerId;
    }

    public static function userForOwner(Companies $company, ?string $ownerId): ?int
    {
        if ($ownerId === null || $ownerId === '') {
            return null;
        }

        return self::pinnedUser($company, $ownerId) ?? ConfigurationEnum::OWNERS->idMap($company)[$ownerId] ?? null;
    }

    public static function pinnedUser(Companies $company, string $ownerId): ?int
    {
        $pinned = UserConfig::query()
            ->where('name', self::pinKey($company))
            ->where('value', $ownerId)
            ->orderBy('users_id')
            ->first();

        return $pinned instanceof UserConfig ? (int) $pinned->users_id : null;
    }

    public static function pinKey(Companies $company): string
    {
        return ConfigurationEnum::OWNER_PIN->value . '_' . $company->getId();
    }
}
