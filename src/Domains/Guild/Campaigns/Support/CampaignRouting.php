<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Kanvas\Notifications\Support\MarketingSigner;

final class CampaignRouting
{
    private const string PURPOSE = 'campaign-routing';

    public static function variables(
        int $appsId,
        int $usersId,
        string $campaignUuid,
        string $recipientUuid
    ): array {
        return [
            'app_id' => $appsId,
            'user_id' => $usersId,
            'campaign_uuid' => $campaignUuid,
            'recipient_uuid' => $recipientUuid,
            'sig' => MarketingSigner::sign(
                self::PURPOSE,
                self::payload(
                    $appsId,
                    $usersId,
                    $campaignUuid,
                    $recipientUuid
                )
            ),
        ];
    }

    public static function verify(array $variables): bool
    {
        foreach (['app_id', 'user_id', 'campaign_uuid', 'recipient_uuid', 'sig'] as $key) {
            if (! isset($variables[$key]) || ! is_scalar($variables[$key])) {
                return false;
            }
        }

        return MarketingSigner::verify(
            self::PURPOSE,
            self::payload(
                (int) $variables['app_id'],
                (int) $variables['user_id'],
                (string) $variables['campaign_uuid'],
                (string) $variables['recipient_uuid']
            ),
            (string) $variables['sig']
        );
    }

    private static function payload(
        int $appsId,
        int $usersId,
        string $campaignUuid,
        string $recipientUuid
    ): string {
        return implode('|', [$appsId, $usersId, $campaignUuid, $recipientUuid]);
    }
}
