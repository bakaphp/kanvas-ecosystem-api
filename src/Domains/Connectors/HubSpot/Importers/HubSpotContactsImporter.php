<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Importers;

use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotContactAction;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Kanvas\Workflow\Integrations\Imports\Importers\ChunkedImporter;
use Override;

/**
 * HubSpot's contacts → People, matched by email to a person the company already has. A contact never
 * creates a lead.
 */
final class HubSpotContactsImporter extends ChunkedImporter
{
    #[Override]
    public function list(array $options): array
    {
        $contacts = HubSpotConnection::of($this->integrationCompany)
            ->client
            ->all('/crm/v3/objects/contacts', ['properties' => 'hs_object_id']);

        return array_map(fn (array $contact): string => (string) $contact['id'], $contacts);
    }

    #[Override]
    public function importOne(mixed $item, array $options): ImportOutcomeEnum
    {
        $connection = HubSpotConnection::of($this->integrationCompany);
        $known = $connection->links()->find(People::class, CustomFieldEnum::CONTACT_ID, (string) $item);
        $people = new SyncHubSpotContactAction($connection, (string) $item)->execute();

        return match (true) {
            $people === null => ImportOutcomeEnum::SKIPPED,
            $known === null && $people->wasRecentlyCreated => ImportOutcomeEnum::CREATED,
            default => ImportOutcomeEnum::UPDATED,
        };
    }
}
