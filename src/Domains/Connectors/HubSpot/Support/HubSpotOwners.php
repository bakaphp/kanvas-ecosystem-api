<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;

/**
 * The owner map MirrorHubSpotOwnersAction keeps on the company, read both ways.
 */
final class HubSpotOwners
{
    public static function ownerForUser(Companies $company, ?int $userId): ?string
    {
        if ($userId === null || $userId === 0) {
            return null;
        }

        $ownerId = array_search($userId, ConfigurationEnum::OWNERS->idMap($company), true);

        return $ownerId === false ? null : (string) $ownerId;
    }

    public static function userForOwner(Companies $company, ?string $ownerId): ?int
    {
        if ($ownerId === null || $ownerId === '') {
            return null;
        }

        return ConfigurationEnum::OWNERS->idMap($company)[$ownerId] ?? null;
    }
}
