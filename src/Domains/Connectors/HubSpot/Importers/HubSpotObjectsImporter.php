<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Importers;

use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Kanvas\Workflow\Integrations\Imports\Importers\ChunkedImporter;
use Override;

/**
 * Lists one HubSpot object type and imports it id by id. Each listed id carries the account it was
 * listed from (`{hub_id}:{id}`): the list is cached across chunks, and a reconnect to another account
 * mid-run would otherwise read the old account's ids in the new one.
 */
abstract class HubSpotObjectsImporter extends ChunkedImporter
{
    abstract protected function objectType(): ObjectTypeEnum;

    abstract protected function importObject(HubSpotConnection $connection, string $objectId): ImportOutcomeEnum;

    #[Override]
    public function list(array $options): array
    {
        $connection = HubSpotConnection::of($this->integrationCompany);
        $objects = $connection->client->all(
            '/crm/v3/objects/' . $this->objectType()->apiName(),
            ['properties' => 'hs_object_id']
        );

        return array_map(fn (array $object): string => $connection->hubId() . ':' . $object['id'], $objects);
    }

    #[Override]
    public function importOne(mixed $item, array $options): ImportOutcomeEnum
    {
        [$hubId, $objectId] = $this->split((string) $item);

        if (! HubSpotConnections::stillOn($this->integrationCompany->refresh(), $hubId)) {
            return ImportOutcomeEnum::SKIPPED;
        }

        return $this->importObject(HubSpotConnection::of($this->integrationCompany), $objectId);
    }

    #[Override]
    public function itemId(mixed $item): string
    {
        return $this->split((string) $item)[1];
    }

    /**
     * An item cached by a run that started before items carried their account is a bare id.
     *
     * @return array{int, string}
     */
    private function split(string $item): array
    {
        if (! str_contains($item, ':')) {
            return [HubSpotConnections::hubIdOf($this->integrationCompany), $item];
        }

        [$hubId, $objectId] = explode(':', $item, 2);

        return [(int) $hubId, $objectId];
    }
}
