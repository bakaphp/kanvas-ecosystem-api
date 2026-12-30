<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Social\Messages\Models\Message;

/**
 * Brings the notes this account's activities already became in line with SyncHubSpotActivityAction:
 * dated when the activity happened and written by its HubSpot owner. Notes synced before it did either
 * carry their sync time and whoever connected HubSpot.
 */
final class BackfillHubSpotNotesAction
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private readonly HubSpotConnection $connection,
    ) {
    }

    /**
     * @return int how many notes were checked against HubSpot
     */
    public function execute(): int
    {
        $checked = 0;

        Message::getByCustomFieldBuilderTransactionSafe(
            CustomFieldEnum::ENGAGEMENT_ID->value,
            null,
            $this->connection->company
        )->chunkById(self::BATCH_SIZE, function ($notes) use (&$checked): void {
            $byType = [];

            foreach ($notes as $note) {
                [$typeId, $activityId] = explode(':', (string) $this->linkOf($note), 2) + [1 => ''];
                $type = ObjectTypeEnum::tryFrom($typeId);

                if ($type !== null && $activityId !== '') {
                    $byType[$type->value][$activityId] = $note;
                }
            }

            foreach ($byType as $typeId => $batch) {
                $checked += $this->backfill(ObjectTypeEnum::from($typeId), $batch);
            }
        });

        return $checked;
    }

    /**
     * @param array<string, Message> $notes activity id => its note
     */
    private function backfill(ObjectTypeEnum $type, array $notes): int
    {
        $inputs = array_map(fn (int|string $id): array => ['id' => (string) $id], array_keys($notes));
        $response = $this->connection->client->post(
            '/crm/v3/objects/' . $type->apiName() . '/batch/read',
            ['properties' => ['hs_timestamp', 'hubspot_owner_id'], 'inputs' => $inputs],
            idempotent: true
        );

        $checked = 0;

        foreach ((array) ($response['results'] ?? []) as $activity) {
            $note = $notes[(string) ($activity['id'] ?? '')] ?? null;

            if ($note instanceof Message) {
                $properties = (array) ($activity['properties'] ?? []);
                SyncHubSpotActivityAction::stampFromHubSpot(
                    $note,
                    $properties,
                    SyncHubSpotActivityAction::authorOf($this->connection, $properties)
                );
                $checked++;
            }
        }

        return $checked;
    }

    private function linkOf(Message $note): ?string
    {
        return $this->connection->links()->objectId($note, CustomFieldEnum::ENGAGEMENT_ID);
    }
}
