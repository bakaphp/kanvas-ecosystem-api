<?php

declare(strict_types=1);

namespace App\Console\Commands\Analytics;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Reporting\Contracts\RefreshableReportInterface;
use Kanvas\Analytics\Reporting\Contracts\ReportDefinitionInterface;
use Kanvas\Analytics\Reporting\Services\ReportRefreshService;
use Kanvas\Analytics\Reporting\Services\ReportSchemaService;
use Kanvas\Analytics\Reporting\Support\ReportRegistry;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Throwable;

/**
 * Rebuild an app's flat reporting rows from Kanvas.
 *
 * Full rebuild is the reconciliation pass — it is the only run that can tell "deleted at source"
 * from "not in this batch", so it is the only one that prunes.
 */
class ReportingRebuildCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:reporting-rebuild
                            {app_id : The application ID}
                            {--company= : Only this company; omit for every company with rows}
                            {--model= : Only this model; omit for all}
                            {--no-prune : Keep rows the source no longer produces}';

    protected $description = 'Rebuild the flat reporting tables for an app';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));

        // Operates on one app; Bouncer scope leaks between runs without this.
        $this->overwriteAppService($app);

        $definitions = $this->definitions($app);

        if ($definitions === []) {
            $this->warn('No reporting models registered for app ' . $app->getId());

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($this->companies($app) as $company) {
            foreach ($definitions as $definition) {
                if ($this->option('model') !== null && $definition->model() !== $this->option('model')) {
                    continue;
                }

                if (! $definition instanceof RefreshableReportInterface) {
                    $this->line(sprintf('  %-14s skipped — no refresh implementation yet', $definition->model()));

                    continue;
                }

                // One report's bad row must not leave every report and company after it stale, so a
                // failure is counted and the run carries on.
                try {
                    [$written, $pruned] = $this->rebuild($definition, $app, $company);

                    $this->info(sprintf(
                        '  company %-8d %-14s %d rows, %d stale removed',
                        $company->getId(),
                        $definition->model(),
                        $written,
                        $pruned
                    ));
                } catch (Throwable $e) {
                    $failed++;
                    $this->error(sprintf(
                        '  company %d %s failed: %s',
                        $company->getId(),
                        $definition->model(),
                        $e->getMessage()
                    ));
                }
            }
        }

        if ($failed > 0) {
            $this->error(sprintf('%d report rebuild(s) failed; every other one ran.', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, ReportDefinitionInterface>
     */
    protected function definitions(Apps $app): array
    {
        return new ReportRegistry()->for($app);
    }

    /**
     * @return array{0: int, 1: int} rows written, stale rows removed
     */
    protected function rebuild(RefreshableReportInterface $definition, Apps $app, Companies $company): array
    {
        $schema = new ReportSchemaService();
        $refresh = new ReportRefreshService($schema);
        $startedAt = date('Y-m-d H:i:s');

        $schema->sync($definition, $app->getId());
        $written = $refresh->refresh($definition, $app, $company);

        $pruned = $this->option('no-prune')
            ? 0
            : $refresh->pruneStale($definition, $app, $company, $startedAt);

        return [$written, $pruned];
    }

    /**
     * @return array<int, Companies>
     */
    protected function companies(Apps $app): array
    {
        if ($this->option('company') !== null) {
            return [Companies::getById((int) $this->option('company'))];
        }

        // Every company that actually has people on this app — deriving it beats maintaining a
        // list, and an app with no data is then a no-op rather than an error.
        //
        // `peoples` lives on `crm` while Companies is on `ecosystem`, so the subquery has to be
        // schema-qualified or MySQL looks for it in the wrong database.
        $companyIds = DB::connection('crm')
            ->table('peoples')
            ->where('apps_id', $app->getId())
            ->where('is_deleted', 0)
            ->distinct()
            ->pluck('companies_id')
            ->all();

        if ($companyIds === []) {
            return [];
        }

        return Companies::query()->whereIn('id', $companyIds)->get()->all();
    }
}
