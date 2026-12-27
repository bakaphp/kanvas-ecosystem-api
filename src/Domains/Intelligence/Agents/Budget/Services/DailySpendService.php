<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Departments\Models\Department;
use Kanvas\HumanResources\Employees\Models\Employee;
use Kanvas\HumanResources\Employees\Services\EmployeeIdentityResolver;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\BudgetLine;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\DailySpend;
use Kanvas\Intelligence\Agents\Budget\Enums\BudgetSettingEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\InProcessUsageService;
use Kanvas\Intelligence\Agents\Services\ModelPricingCalculator;

/**
 * What a company's agents spent today, in the company's own day. A coding job counts whole on the day it
 * started. Hermes and OpenClaw are not here: their usage arrives a day late.
 *
 * Scoped by the company's id, never the model: with an app key bound, the model reads every company.
 */
class DailySpendService
{
    public function __construct(
        private readonly InProcessUsageService $usage,
        private readonly ModelPricingCalculator $calculator,
    ) {
    }

    public function today(Apps $app, Companies $company): DailySpend
    {
        $day = Carbon::now($company->getTimezoneOrUtc())->startOfDay();
        $storedIn = (string) config('app.timezone');
        $from = $day->copy()->setTimezone($storedIn);

        // Deleted agents too: what one spent this morning was still spent.
        $agents = Agent::withTrashed()
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->get(['id', 'name', 'user_id'])
            ->keyBy('id');

        $turns = $agents->isEmpty() ? collect() : $this->usage->between(
            from: $from,
            before: $day->copy()->addDay()->setTimezone($storedIn),
            appId: $app->getId(),
            agentIds: $agents->modelKeys(),
        );
        $jobs = AgentTaskSession::query()
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->where('started_at', '>=', $from)
            ->get(['id', 'agent_id', 'model', 'estimated_cost', 'credential_source']);

        $spentByAgent = $this->spentByAgent($turns, $jobs);
        $departmentByUser = new EmployeeIdentityResolver()
            ->fromUsers($agents->pluck('user_id')->filter()->unique()->values()->all(), $company, $app)
            ->map(fn (Employee $employee): ?Department => $employee->department);
        $departmentOf = $agents->map(fn (Agent $agent): ?Department => $departmentByUser->get($agent->user_id));

        return new DailySpend(
            day: $day,
            company: new BudgetLine(
                name: (string) $company->name,
                spent: (float) $spentByAgent->sum(),
                budget: $this->companyBudget($company),
            ),
            departments: $this->departmentLines($app, $company, $spentByAgent, $departmentOf),
            agents: $spentByAgent
                ->sortDesc()
                ->map(fn (float $spent, int $agentId): array => [
                    'agent_id' => $agentId,
                    'name' => (string) ($agents->get($agentId)?->name ?? 'Unknown agent'),
                    'department' => $departmentOf->get($agentId)?->name,
                    'spent' => $spent,
                ])
                ->values()
                ->all(),
            unpricedModels: $this->unpricedModels($turns, $jobs),
            jobsOnPlan: $jobs->filter(fn (AgentTaskSession $job): bool => $job->usesSubscription())->count(),
        );
    }

    public function companyBudget(Companies $company): ?float
    {
        $budget = $company->get(BudgetSettingEnum::COMPANY_DAILY_BUDGET->value);

        return is_numeric($budget) && (float) $budget > 0 ? (float) $budget : null;
    }

    /**
     * @param Collection<int, object>           $turns
     * @param Collection<int, AgentTaskSession> $jobs
     *
     * @return Collection<int, float>
     */
    private function spentByAgent(Collection $turns, Collection $jobs): Collection
    {
        $spent = [];

        foreach ($turns as $turn) {
            $spent[(int) $turn->agent_id] = ($spent[(int) $turn->agent_id] ?? 0.0) + (float) $turn->cost;
        }

        foreach ($jobs as $job) {
            $spent[(int) $job->agent_id] = ($spent[(int) $job->agent_id] ?? 0.0) + (float) $job->estimated_cost;
        }

        return collect($spent);
    }

    /**
     * Departments with a budget or with spend today. What an agent spends counts for its department and for
     * every department above it.
     *
     * @param Collection<int, float>           $spentByAgent
     * @param Collection<int, Department|null> $departmentOf
     *
     * @return list<BudgetLine>
     */
    private function departmentLines(
        Apps $app,
        Companies $company,
        Collection $spentByAgent,
        Collection $departmentOf
    ): array {
        // Deleted ones too, or spend would stop climbing at a deleted department in the middle.
        $departments = Department::withTrashed()
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->orderBy('name')
            ->get()
            ->keyBy('id');
        $spent = [];

        foreach ($spentByAgent as $agentId => $amount) {
            $id = $departmentOf->get($agentId)?->getId();
            $counted = [];

            while ($id !== null && ! isset($counted[$id])) {
                $counted[$id] = true;
                $spent[$id] = ($spent[$id] ?? 0.0) + $amount;
                $id = $departments->get($id)?->parent_id;
            }
        }

        return $departments
            ->filter(fn (Department $department): bool => ! $department->is_deleted
                && ($department->daily_budget !== null || isset($spent[$department->getId()])))
            ->map(fn (Department $department): BudgetLine => new BudgetLine(
                name: $department->name,
                spent: $spent[$department->getId()] ?? 0.0,
                budget: $department->daily_budget !== null ? (float) $department->daily_budget : null,
                departmentId: $department->getId(),
                managerEmployeeId: $department->manager_employee_id,
            ))
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, object>           $turns
     * @param Collection<int, AgentTaskSession> $jobs
     *
     * @return list<string>
     */
    private function unpricedModels(Collection $turns, Collection $jobs): array
    {
        $ofTurns = $turns
            ->filter(fn (object $turn): bool => (int) $turn->input_tokens
                + (int) $turn->output_tokens
                + (int) $turn->cache_read
                + (int) $turn->cache_write > 0)
            ->map(fn (object $turn): string => (string) ($turn->model ?? 'model not recorded'));
        $ofJobs = $jobs
            ->filter(fn (AgentTaskSession $job): bool => $job->model !== null && ! $job->usesSubscription())
            ->map(fn (AgentTaskSession $job): string => (string) $job->model);

        return $ofTurns
            ->toBase()
            ->concat($ofJobs)
            ->unique()
            ->reject(fn (string $model): bool => $this->calculator->hasPricingFor(
                ModelPricingCalculator::inferProvider($model),
                $model
            ))
            ->values()
            ->all();
    }
}
