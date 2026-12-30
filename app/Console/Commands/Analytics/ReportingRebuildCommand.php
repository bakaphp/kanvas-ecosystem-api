<?php

declare(strict_types=1);

namespace App\Console\Commands\Analytics;

use Baka\Traits\KanvasJobsTrait;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Kanvas\Analytics\Reporting\Contracts\RefreshableReportInterface;
use Kanvas\Analytics\Reporting\Contracts\ReportDefinitionInterface;
use Kanvas\Analytics\Reporting\Contracts\WindowedReportInterface;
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
 *
 * `--since` re-reads a recent window instead, for the reports too large to rebuild whole. It never
 * prunes, and it keeps no record of the last run: the window is a look-back from now.
 */
class ReportingRebuildCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:reporting-rebuild
                            {app_id? : The application ID}
                            {--all-apps : Every app that has reporting models, instead of one app id}
                            {--company= : Only this company; omit for every company with rows}
                            {--model= : Only this model; omit for all}
                            {--since= : Only what changed in this look-back, e.g. 20m, 6h, 35d}
                            {--no-prune : Keep rows the source no longer produces}';

    protected $description = 'Rebuild the flat reporting tables for an app';

    /** @var array<string, true> */
    private array $synced = [];

    /** @var array<int, array<int, Companies>> app id => its companies */
    private array $appCompanies = [];

    public function handle(): int
    {
        if ($this->argument('app_id') === null && ! $this->option('all-apps')) {
            $this->error('Give an app id, or --all-apps to run every app that has reporting models.');

            return self::FAILURE;
        }

        $since = $this->since();
        $failed = 0;

        foreach ($this->apps() as $app) {
            // Bouncer scope leaks from one app to the next without this.
            $this->overwriteAppService($app);

            $definitions = $this->definitions($app);

            if ($definitions === [] && $this->argument('app_id') !== null) {
                $this->warn('No reporting models registered for app ' . $app->getId());
            }

            // Before the company lookup: the scheduled run visits every app for one model.
            $wanted = array_filter(
                $definitions,
                fn (ReportDefinitionInterface $definition): bool => $this->wants($definition, $since)
            );

            if ($wanted !== []) {
                $failed += $this->rebuildApp($app, $wanted, $since);
            }
        }

        if ($failed > 0) {
            $this->error(sprintf('%d report rebuild(s) failed; every other one ran.', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param array<string, ReportDefinitionInterface> $definitions
     *
     * @return int failed rebuilds
     */
    protected function rebuildApp(Apps $app, array $definitions, ?CarbonInterface $since): int
    {
        $failed = 0;

        foreach ($definitions as $definition) {
            if (! $definition instanceof RefreshableReportInterface) {
                $this->line(sprintf('  %-14s skipped — no refresh implementation yet', $definition->model()));

                continue;
            }

            foreach ($this->companiesFor($definition, $app, $since) as $company) {
                // One report's bad row must not leave every report and company after it stale, so a
                // failure is counted and the run carries on.
                try {
                    [$written, $pruned] = $since !== null
                        ? [$this->rebuildSince($definition, $app, $company, $since), 0]
                        : $this->rebuild($definition, $app, $company);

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

        return $failed;
    }

    /**
     * A look-back asks the report which companies have anything in the window. A full rebuild, or one
     * company named on the command line, goes through `companies()`.
     *
     * @return array<int, Companies>
     */
    protected function companiesFor(
        RefreshableReportInterface $definition,
        Apps $app,
        ?CarbonInterface $since
    ): array {
        $asksTheReport = $since !== null
            && $this->option('company') === null
            && $definition instanceof WindowedReportInterface;

        if (! $asksTheReport) {
            return $this->appCompanies[$app->getId()] ??= $this->companies($app);
        }

        $companyIds = $definition->companiesSince($app, $since);

        return $companyIds === [] ? [] : Companies::query()->whereIn('id', $companyIds)->get()->all();
    }

    protected function wants(ReportDefinitionInterface $definition, ?CarbonInterface $since): bool
    {
        if ($this->option('model') !== null && $definition->model() !== $this->option('model')) {
            return false;
        }

        return $since === null || $definition instanceof WindowedReportInterface;
    }

    /**
     * @return iterable<Apps>
     */
    protected function apps(): iterable
    {
        if ($this->argument('app_id') !== null) {
            return [Apps::getById((int) $this->argument('app_id'))];
        }

        return Apps::query()->notDeleted()->cursor();
    }

    protected function since(): ?CarbonInterface
    {
        $lookBack = $this->option('since');

        if ($lookBack === null) {
            return null;
        }

        // fromString() reads anything it cannot parse as an empty interval, which would run as a
        // look-back of nothing and report success.
        $interval = CarbonInterval::fromString((string) $lookBack);

        if ($interval->totalSeconds <= 0) {
            throw new InvalidArgumentException(sprintf(
                '--since "%s" is not a look-back such as 20m, 6h or 35d.',
                $lookBack
            ));
        }

        return Carbon::now()->sub($interval);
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
        $refresh = new ReportRefreshService($this->syncedSchema($definition, $app));
        $startedAt = date('Y-m-d H:i:s');

        $written = $refresh->refresh($definition, $app, $company);

        $pruned = $this->option('no-prune')
            ? 0
            : $refresh->pruneStale($definition, $app, $company, $startedAt);

        $refresh->markFilled($definition, $app, $company);

        return [$written, $pruned];
    }

    /**
     * @return int rows written
     */
    protected function rebuildSince(
        WindowedReportInterface $definition,
        Apps $app,
        Companies $company,
        CarbonInterface $since
    ): int {
        $refresh = new ReportRefreshService($this->syncedSchema($definition, $app));
        $written = $refresh->refreshSince($definition, $app, $company, $since);
        $refresh->markFilled($definition, $app, $company);

        return $written;
    }

    /**
     * Once per table and run: the diff reads `information_schema`, and a run visits every company.
     */
    protected function syncedSchema(RefreshableReportInterface $definition, Apps $app): ReportSchemaService
    {
        $schema = new ReportSchemaService();
        $table = $schema->tableFor($definition, $app->getId());

        if (! isset($this->synced[$table])) {
            $schema->sync($definition, $app->getId());
            $this->synced[$table] = true;
        }

        return $schema;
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
