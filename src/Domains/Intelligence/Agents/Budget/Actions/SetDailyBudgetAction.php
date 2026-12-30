<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Departments\Models\Department;
use Kanvas\Intelligence\Agents\Budget\Enums\BudgetSettingEnum;
use Kanvas\Intelligence\Agents\Budget\Services\DailySpendService;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\Users\Models\Users;

class SetDailyBudgetAction
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
        private readonly Users $setBy,
        /** In USD; null removes the limit. */
        private readonly ?float $amount,
        /** Null sets the company's own budget. */
        private readonly ?Department $department = null,
    ) {
    }

    public function execute(): void
    {
        if ($this->amount !== null && $this->amount < 0.01) {
            throw new ValidationException('A daily budget has to be at least one cent.');
        }

        $before = $this->department !== null
            ? $this->department->daily_budget
            : app(DailySpendService::class)->companyBudget($this->company);

        $this->store();

        new AppendEventAction(new EventData(
            app: $this->app,
            company: $this->company,
            sourceDomain: 'intelligence',
            eventType: 'agents.budget.changed',
            sourceEntityType: $this->department !== null ? Department::class : Companies::class,
            sourceEntityId: ($this->department ?? $this->company)->getId(),
            actorType: Users::class,
            actorId: $this->setBy->getId(),
            payload: ['from' => $before !== null ? (float) $before : null, 'to' => $this->amount],
        ))->execute();
    }

    private function store(): void
    {
        if ($this->department !== null) {
            $this->department->daily_budget = $this->amount;
            $this->department->saveOrFail();

            return;
        }

        $key = BudgetSettingEnum::COMPANY_DAILY_BUDGET->value;
        $this->amount !== null ? $this->company->set($key, $this->amount) : $this->company->del($key);
    }
}
