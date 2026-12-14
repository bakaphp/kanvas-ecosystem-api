<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Importers;

use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotContactAction;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Override;

/**
 * HubSpot's contacts → People, matched by email to a person the company already has. A contact never
 * creates a lead.
 */
final class HubSpotContactsImporter extends HubSpotObjectsImporter
{
    #[Override]
    protected function objectType(): ObjectTypeEnum
    {
        return ObjectTypeEnum::CONTACT;
    }

    #[Override]
    protected function importObject(HubSpotConnection $connection, string $objectId): ImportOutcomeEnum
    {
        $known = $connection->links()->find(People::class, CustomFieldEnum::CONTACT_ID, $objectId);
        $people = new SyncHubSpotContactAction($connection, $objectId)->execute();

        return match (true) {
            $people === null => ImportOutcomeEnum::SKIPPED,
            $known === null && $people->wasRecentlyCreated => ImportOutcomeEnum::CREATED,
            default => ImportOutcomeEnum::UPDATED,
        };
    }
}
