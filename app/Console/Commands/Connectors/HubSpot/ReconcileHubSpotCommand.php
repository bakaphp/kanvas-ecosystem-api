<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\HubSpot;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Jobs\ReconcileHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

class ReconcileHubSpotCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:hubspot-reconcile';

    protected $description = 'Queue a catch-up of every synced HubSpot connection: what changed on either side since its last run';

    public function handle(): int
    {
        $connections = HubSpotConnections::all()
            ->filter(fn (IntegrationsCompany $row): bool => $row->getSyncState() === SyncStateEnum::SYNCED->value);

        foreach ($connections as $connection) {
            $app = Apps::getById((int) $connection->apps_id);
            $this->overwriteAppService($app);

            ReconcileHubSpotConnectionJob::dispatch($connection, $app);
            $this->info("App {$app->getId()} company {$connection->companies_id}: queued");
        }

        return self::SUCCESS;
    }
}
