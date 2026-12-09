<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Jobs\ArchiveHubSpotRecordJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Reads the HubSpot id off a record being deleted and queues its deletion in HubSpot. Runs while the
 * record still carries its link; the HubSpot call itself is queued.
 */
final class QueueHubSpotArchiveAction
{
    public function __construct(
        private readonly Model $record,
        private readonly IntegrationsCompany $integrationCompany,
        private readonly CustomFieldEnum $link,
        private readonly string $objectType,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $client = HubSpotClient::for($this->integrationCompany);
        $objectId = $client->links()->objectId($this->record, $this->link);

        if ($objectId === null || HubSpotLink::isDeleted($this->record, $this->link)) {
            return ['skipped' => 'Not linked to a HubSpot record.'];
        }

        ArchiveHubSpotRecordJob::dispatch(
            $this->integrationCompany,
            Apps::getById((int) $this->integrationCompany->apps_id),
            $client->hubId,
            $this->objectType,
            $objectId
        );

        return ['queued' => $this->objectType . '/' . $objectId];
    }
}
