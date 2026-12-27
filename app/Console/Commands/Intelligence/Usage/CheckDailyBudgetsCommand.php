<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Usage;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\HumanResources\Departments\Models\Department;
use Kanvas\Intelligence\Agents\Budget\Actions\WarnAboutDailyBudgetAction;
use Kanvas\Intelligence\Agents\Budget\Enums\BudgetSettingEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Throwable;

class CheckDailyBudgetsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas-intelligence:check-daily-budgets';

    protected $description = 'Warn the owner of each company whose agents used 80% or all of a daily budget.';

    public function handle(): int
    {
        foreach ($this->tenants() as [$appId, $companyId]) {
            try {
                $app = Apps::getById($appId);
                $this->overwriteAppService($app);

                $announced = new WarnAboutDailyBudgetAction($app, Companies::getById($companyId))->execute();
                $this->line(sprintf('App %d, company %d: %d warned', $appId, $companyId, $announced));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Only tenants that set a budget. The company's own is not stored per app, so it goes with the apps its
     * agents are in.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function tenants(): array
    {
        $companyIds = CompaniesSettings::query()
            ->where('name', BudgetSettingEnum::COMPANY_DAILY_BUDGET->value)
            ->pluck('companies_id');

        // Deleted agents too: a company whose last agent is gone still spent what it spent today.
        $withCompanyBudget = Agent::withTrashed()
            ->whereIn('companies_id', $companyIds)
            ->distinct()
            ->toBase()
            ->get(['apps_id', 'companies_id']);
        $withDepartmentBudget = Department::query()
            ->notDeleted()
            ->whereNotNull('daily_budget')
            ->distinct()
            ->toBase()
            ->get(['apps_id', 'companies_id']);

        return $withCompanyBudget
            ->concat($withDepartmentBudget)
            ->map(static fn (object $row): array => [(int) $row->apps_id, (int) $row->companies_id])
            ->unique(static fn (array $tenant): string => implode(':', $tenant))
            ->values()
            ->all();
    }
}
