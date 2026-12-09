<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Mapping;

use Carbon\Carbon;
use Kanvas\Connectors\HubSpot\Support\HubSpotOwners;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * Lead ↔ HubSpot deal properties.
 */
final class DealProperties
{
    public const array NAMES = [
        'dealname',
        'description',
        'pipeline',
        'dealstage',
        'hubspot_owner_id',
        'closedate',
        'closed_lost_reason',
    ];

    /**
     * @param array{pipeline_id: string, stage_id: string} $stageLink
     * @return array<string, string>
     */
    public static function fromLead(Lead $lead, array $stageLink): array
    {
        return [
            'dealname' => self::dealName($lead),
            'description' => (string) $lead->description,
            'pipeline' => $stageLink['pipeline_id'],
            'dealstage' => $stageLink['stage_id'],
            'hubspot_owner_id' => (string) HubSpotOwners::ownerForUser($lead->company, (int) $lead->leads_owner_id),
            'closedate' => $lead->closed_at !== null ? self::dateTime($lead->closed_at) : '',
            'closed_lost_reason' => (string) $lead->reason_lost,
        ];
    }

    public static function dateTime(mixed $value): string
    {
        return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function dealName(Lead $lead): string
    {
        $name = trim((string) $lead->title);

        if ($name === '') {
            $name = trim($lead->firstname . ' ' . $lead->lastname);
        }

        return $name !== '' ? $name : 'Lead #' . $lead->getId();
    }
}
