<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Illuminate\Console\Command;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;

class SweepCampaignLeasesCommand extends Command
{
    protected $signature = 'kanvas:campaigns-sweep-leases';

    protected $description = 'Settle campaign rows whose claim lease expired';

    public function handle(): int
    {
        $this->info('Expired leases settled: ' . CampaignClaims::expireLeases());

        return self::SUCCESS;
    }
}
