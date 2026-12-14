<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Importers;

use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotDealAction;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Kanvas\Workflow\Integrations\Imports\Models\IntegrationImport;
use Override;

/**
 * HubSpot's deals → leads, each with its contacts. A deal adopts its person's single open lead that
 * isn't in HubSpot yet (counted as updated) instead of creating a second one, so a lead the customer
 * already had in both systems ends up linked, not duplicated.
 */
final class HubSpotDealsImporter extends HubSpotObjectsImporter
{
    #[Override]
    protected function objectType(): ObjectTypeEnum
    {
        return ObjectTypeEnum::DEAL;
    }

    #[Override]
    protected function importObject(HubSpotConnection $connection, string $objectId): ImportOutcomeEnum
    {
        $known = $connection->links()->find(Lead::class, CustomFieldEnum::DEAL_ID, $objectId);
        $lead = new SyncHubSpotDealAction($connection, $objectId, matchExisting: true)->execute();

        return match (true) {
            $lead === null => ImportOutcomeEnum::SKIPPED,
            $known === null && $lead->wasRecentlyCreated => ImportOutcomeEnum::CREATED,
            default => ImportOutcomeEnum::UPDATED,
        };
    }

    #[Override]
    public function completed(IntegrationImport $run): ?array
    {
        if (($run->options['then_contacts'] ?? true) !== true) {
            return null;
        }

        return $this->startFollowUp('contacts');
    }
}
