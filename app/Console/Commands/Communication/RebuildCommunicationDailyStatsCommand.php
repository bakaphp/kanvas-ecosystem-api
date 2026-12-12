<?php

declare(strict_types=1);

namespace App\Console\Commands\Communication;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\Models\DailyStat;
use Kanvas\Companies\Models\Companies;

/**
 * Recounts the daily totals from the deliveries: on deploy after the report backfill, and whenever a
 * number is in doubt. Deliveries older than the totals get their day first, on their company's clock.
 *
 * A row-chunk recount with no app in scope, so no app service is bound.
 */
class RebuildCommunicationDailyStatsCommand extends Command
{
    protected $signature = 'communication:rebuild-daily-stats
        {--company= : Only this company id}
        {--chunk=500 : Deliveries per batch when dating old ones}';

    protected $description = 'Recount communication_daily_stats from the deliveries.';

    /**
     * @var array<int, Companies|null>
     */
    private array $companies = [];

    public function handle(): int
    {
        $companyId = $this->option('company') !== null ? (int) $this->option('company') : null;

        $dated = $this->dateOldDeliveries(max(1, (int) $this->option('chunk')), $companyId);
        $this->info('Deliveries dated: ' . $dated . '.');

        $companyIds = $companyId !== null
            ? [$companyId]
            : Delivery::query()->distinct()->pluck('companies_id')->map(fn ($id): int => (int) $id)->all();

        foreach ($companyIds as $id) {
            DailyStat::rebuildCompany($id);
        }

        $this->info('Companies recounted: ' . count($companyIds) . '.');

        return self::SUCCESS;
    }

    /**
     * Written straight to the table: the model's save would count each one a second time.
     */
    private function dateOldDeliveries(int $chunk, ?int $companyId): int
    {
        $dated = 0;

        Delivery::query()
            ->whereNull('stats_day')
            ->when($companyId !== null, fn ($query) => $query->where('companies_id', $companyId))
            ->select(['id', 'companies_id', 'created_at'])
            ->chunkById($chunk, function (Collection $deliveries) use (&$dated): void {
                $byDay = [];

                foreach ($deliveries as $delivery) {
                    $day = Delivery::dayOn($delivery->created_at, $this->company((int) $delivery->companies_id));
                    $byDay[$day][] = $delivery->getId();
                }

                foreach ($byDay as $day => $ids) {
                    $dated += Delivery::query()->whereKey($ids)->toBase()->update(['stats_day' => $day]);
                }
            });

        return $dated;
    }

    private function company(int $id): ?Companies
    {
        if (! array_key_exists($id, $this->companies)) {
            $this->companies[$id] = Companies::query()->find($id);
        }

        return $this->companies[$id];
    }
}
