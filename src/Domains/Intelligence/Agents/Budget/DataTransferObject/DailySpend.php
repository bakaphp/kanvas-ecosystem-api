<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\DataTransferObject;

use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

final readonly class DailySpend
{
    /**
     * @param list<BudgetLine> $departments
     * @param list<array{agent_id: int, name: string, department: string|null, spent: float}> $agents highest first
     * @param list<string> $unpricedModels models that ran today with no price, so their cost is missing here
     * @param int $jobsOnPlan coding jobs started today on a subscription, which cost no dollars
     */
    public function __construct(
        public Carbon $day,
        public BudgetLine $company,
        public array $departments,
        public array $agents,
        public array $unpricedModels,
        public int $jobsOnPlan,
    ) {
    }

    /**
     * @return list<BudgetLine>
     */
    public function lines(): array
    {
        return [$this->company, ...$this->departments];
    }

    /**
     * @return array<string, mixed>
     */
    public function toReport(): array
    {
        return [
            'day' => $this->day->toDateString(),
            'timezone' => $this->day->timezoneName,
            'company' => $this->company->toReport(),
            'departments' => array_map(static fn (BudgetLine $line): array => $line->toReport(), $this->departments),
            'agents' => array_map(
                static fn (array $agent): array => [...$agent, 'spent' => (string) Number::currency($agent['spent'], 'USD')],
                $this->agents,
            ),
            'coding_jobs_on_a_subscription' => $this->jobsOnPlan,
            'models_without_a_price' => $this->unpricedModels,
        ];
    }
}
