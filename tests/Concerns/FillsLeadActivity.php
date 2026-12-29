<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;
use Kanvas\Analytics\Reporting\Services\ReportRefreshService;
use Kanvas\Analytics\Reporting\Services\ReportSchemaService;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;

/**
 * Fills the lead activity table for a test's companies and removes what it wrote.
 *
 * The reporting connection is in no test's transaction list (its DDL would commit the others), so
 * the rows outlive the test unless `clearLeadActivity()` runs in tearDown.
 */
trait FillsLeadActivity
{
    /** @var array<int, array{0: Apps, 1: Companies}> */
    private array $leadActivityCompanies = [];

    protected function fillLeadActivity(Apps $app, Companies ...$companies): void
    {
        $this->syncLeadActivityTable($app);

        foreach ($companies as $company) {
            $this->trackLeadActivity($app, $company);
            new ReportRefreshService()->refresh(new LeadActivityDefinition(), $app, $company);
        }
    }

    protected function fillLeadActivitySince(Apps $app, Companies $company, CarbonInterface $since): void
    {
        $this->syncLeadActivityTable($app);
        $this->trackLeadActivity($app, $company);

        new ReportRefreshService()->refreshSince(new LeadActivityDefinition(), $app, $company, $since);
    }

    protected function trackLeadActivity(Apps $app, Companies $company): void
    {
        $this->leadActivityCompanies[$company->getId()] = [$app, $company];
    }

    /**
     * @return array<int, object> activity id => row
     */
    protected function leadActivityRows(Apps $app, Companies $company): array
    {
        return LeadActivityDefinition::query($app, $company)->get()->keyBy('activity_id')->all();
    }

    /**
     * Every company's rows: only for asserting what must not be there.
     */
    protected function leadActivityTable(Apps $app): Builder
    {
        $schema = new ReportSchemaService();

        return $schema->connection()->table($schema->tableFor(new LeadActivityDefinition(), $app->getId()));
    }

    protected function clearLeadActivity(): void
    {
        foreach ($this->leadActivityCompanies as [$app, $company]) {
            LeadActivityDefinition::query($app, $company)->delete();
        }

        $this->leadActivityCompanies = [];
    }

    protected function syncLeadActivityTable(Apps $app): void
    {
        $schema = new ReportSchemaService();
        $definition = new LeadActivityDefinition();

        try {
            $schema->sync($definition, $app->getId());
        } catch (QueryException $e) {
            // A sibling paratest worker can create the table between the check and the CREATE.
            if (! $schema->tableExists($schema->tableFor($definition, $app->getId()))) {
                throw $e;
            }
        }
    }
}
