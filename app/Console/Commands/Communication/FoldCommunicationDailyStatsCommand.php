<?php

declare(strict_types=1);

namespace App\Console\Commands\Communication;

use Illuminate\Console\Command;
use Kanvas\Communication\Reports\Models\DailyStat;

/**
 * Moves the delivery writes' changes into the daily totals. A report reads both, so this only keeps
 * the changes table small. No app in scope, so no app service is bound.
 */
class FoldCommunicationDailyStatsCommand extends Command
{
    protected $signature = 'communication:fold-daily-stats';

    protected $description = 'Fold pending delivery changes into communication_daily_stats.';

    public function handle(): int
    {
        $this->info('Changes folded: ' . DailyStat::fold() . '.');

        return self::SUCCESS;
    }
}
