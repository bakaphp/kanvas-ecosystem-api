<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\HubSpot;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Actions\BackfillHubSpotNotesAction;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Throwable;

class BackfillHubSpotNotesCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:hubspot-backfill-notes';

    protected $description = 'Date notes synced from HubSpot when they happened and credit them to their owner';

    public function handle(): int
    {
        foreach (HubSpotConnections::synced() as $row) {
            $app = Apps::getById((int) $row->apps_id);
            $this->overwriteAppService($app);

            try {
                $checked = new BackfillHubSpotNotesAction(HubSpotConnection::of($row))->execute();
                $this->info("App {$app->getId()} company {$row->companies_id}: {$checked} notes checked");
            } catch (Throwable $e) {
                report($e);
                $this->error("App {$app->getId()} company {$row->companies_id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
