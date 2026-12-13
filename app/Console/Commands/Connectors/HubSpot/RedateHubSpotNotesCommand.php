<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\HubSpot;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Actions\RedateHubSpotNotesAction;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Throwable;

class RedateHubSpotNotesCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:hubspot-redate-notes';

    protected $description = 'Date notes synced from HubSpot activities with when each activity happened';

    public function handle(): int
    {
        foreach (HubSpotConnections::synced() as $row) {
            $app = Apps::getById((int) $row->apps_id);
            $this->overwriteAppService($app);

            try {
                $checked = new RedateHubSpotNotesAction(HubSpotConnection::of($row))->execute();
                $this->info("App {$app->getId()} company {$row->companies_id}: {$checked} notes checked");
            } catch (Throwable $e) {
                report($e);
                $this->error("App {$app->getId()} company {$row->companies_id}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
