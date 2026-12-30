<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Importers;

use Kanvas\Connectors\HubSpot\Actions\BackfillHubSpotNotesAction;
use Kanvas\Connectors\HubSpot\Actions\MirrorHubSpotOwnersAction;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Workflow\Integrations\Imports\Importers\SingleRunImporter;
use Override;

/**
 * Matches HubSpot owners to the company's users now instead of at the next reconcile, then dates and
 * credits the notes already synced. Never creates a user: the owners it can't match are reported, to
 * invite them or pin them (ConfigurationEnum::OWNER_PIN).
 */
final class HubSpotUsersImporter extends SingleRunImporter
{
    #[Override]
    public function run(array $options): array
    {
        $connection = HubSpotConnection::of($this->integrationCompany);
        $owners = new MirrorHubSpotOwnersAction($connection->client);
        $owners->execute();

        return [
            'owners_matched' => $owners->matched(),
            'owners_unmatched' => $owners->unmatched(),
            'notes_checked' => new BackfillHubSpotNotesAction($connection)->execute(),
        ];
    }
}
