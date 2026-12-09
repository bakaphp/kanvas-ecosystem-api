<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotRetries;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Throwable;

/**
 * Deletes a record in HubSpot because it was deleted in Kanvas. HubSpot's delete is a soft delete:
 * the record goes to its recycle bin, restorable there for 90 days.
 *
 * Takes the HubSpot id, not the Kanvas record: by the time it runs the record is soft-deleted (a
 * queued model is restored without its deleted rows) and a lead's custom fields are wiped.
 */
final class ArchiveHubSpotRecordJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly IntegrationsCompany $integrationCompany,
        public readonly Apps $app,
        public readonly int $hubId,
        public readonly string $objectType,
        public readonly string $objectId,
    ) {
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        if (! HubSpotConnections::stillOn($this->integrationCompany->refresh(), $this->hubId)) {
            return;
        }

        try {
            HubSpotClient::for($this->integrationCompany)
                ->delete('/crm/v3/objects/' . $this->objectType . '/' . rawurlencode($this->objectId));
        } catch (HubSpotApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * Nothing else would delete it later: the Kanvas record is gone and its link with it.
     */
    public function failed(Throwable $exception): void
    {
        new HubSpotRetries($this->integrationCompany, $this->hubId)->add([
            'archive' => $this->objectType,
            'id' => $this->objectId,
        ]);
    }
}
