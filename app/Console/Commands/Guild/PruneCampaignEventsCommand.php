<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Illuminate\Console\Command;
use Kanvas\Guild\Campaigns\Actions\PruneCampaignEventsAction;

class PruneCampaignEventsCommand extends Command
{
    protected $signature = 'kanvas:campaigns-prune-events';

    protected $description = 'Delete applied campaign provider events past their retention window';

    public function handle(): int
    {
        $this->info('Campaign events deleted: ' . new PruneCampaignEventsAction()->execute());

        return self::SUCCESS;
    }
}
