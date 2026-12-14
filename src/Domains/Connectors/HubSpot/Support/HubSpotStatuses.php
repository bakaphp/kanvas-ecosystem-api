<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;

/**
 * The status map EnsureHubSpotStatusesAction keeps on the company.
 */
final class HubSpotStatuses
{
    /**
     * The status a lead takes in a stage, from the stage's link.
     *
     * @param array{closed: bool, probability: float} $stageLink
     */
    public static function forStage(Companies $company, array $stageLink): ?int
    {
        $map = self::map($company);

        if (! $stageLink['closed']) {
            return $map['open'] ?? null;
        }

        return $stageLink['probability'] >= 1.0 ? ($map['won'] ?? null) : ($map['lost'] ?? null);
    }

    /**
     * Whether the lead's status is one the sync owns: true for won, false for lost, null for the rest.
     */
    public static function closedOutcome(Companies $company, ?int $statusId): ?bool
    {
        $map = self::map($company);

        return match (true) {
            $statusId === null => null,
            $statusId === ($map['won'] ?? null) => true,
            $statusId === ($map['lost'] ?? null) => false,
            default => null,
        };
    }

    /**
     * @return array{open?: int, won?: int, lost?: int}
     */
    private static function map(Companies $company): array
    {
        return ConfigurationEnum::STATUS_MAP->idMap($company);
    }
}
