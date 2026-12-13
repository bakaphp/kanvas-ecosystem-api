<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Importers;

use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotCompanyAction;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Override;

/**
 * HubSpot's companies → Organizations, matched by name to one the company already has, with the
 * company's contacts that are already People added to it.
 */
final class HubSpotCompaniesImporter extends HubSpotObjectsImporter
{
    #[Override]
    protected function objectType(): ObjectTypeEnum
    {
        return ObjectTypeEnum::COMPANY;
    }

    #[Override]
    protected function importObject(HubSpotConnection $connection, string $objectId): ImportOutcomeEnum
    {
        $known = $connection->links()->find(Organization::class, CustomFieldEnum::COMPANY_ID, $objectId);
        $organization = new SyncHubSpotCompanyAction($connection, $objectId)->execute();

        return match (true) {
            $organization === null => ImportOutcomeEnum::SKIPPED,
            $known === null && $organization->wasRecentlyCreated => ImportOutcomeEnum::CREATED,
            default => ImportOutcomeEnum::UPDATED,
        };
    }
}
