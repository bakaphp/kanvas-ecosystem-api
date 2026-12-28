<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\HumanResources\Employees\Models\Employee;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\BudgetLine;
use Kanvas\Intelligence\Agents\Budget\Notifications\DailyBudgetNotification;
use Kanvas\Intelligence\Agents\Budget\Services\DailySpendService;
use Kanvas\Users\Models\Users;

/**
 * Tells the company's owner, and the department's manager, that a budget is almost used or used up.
 * Each level once a day per budget; a budget that is raised warns again.
 */
class WarnAboutDailyBudgetAction
{
    private const int REMEMBER_HOURS = 48;

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $company,
    ) {
    }

    /**
     * @return int how many budgets were announced
     */
    public function execute(): int
    {
        $spend = app(DailySpendService::class)->today($this->app, $this->company);
        $announced = 0;

        foreach ($spend->lines() as $line) {
            $level = $line->level();

            if ($level === null) {
                continue;
            }

            $key = implode(':', [
                'agents-budget-warned',
                $this->app->getId(),
                $this->company->getId(),
                $line->departmentId ?? 'company',
                $spend->day->toDateString(),
                $line->budget,
                $level->value,
            ]);

            if (Cache::has($key)) {
                continue;
            }

            foreach ($this->recipients($line) as $user) {
                $user->notify(new DailyBudgetNotification(
                    $this->app,
                    $this->company,
                    $line,
                    $spend,
                    $level
                ));
            }

            // Only once told: a warning that failed to go out is tried again on the next run.
            Cache::put($key, true, now()->addHours(self::REMEMBER_HOURS));
            $announced++;
        }

        return $announced;
    }

    /**
     * @return list<Users>
     */
    private function recipients(BudgetLine $line): array
    {
        $manager = $line->managerEmployeeId !== null
            ? Employee::query()
                ->fromApp($this->app)
                ->fromCompany($this->company->getId())
                ->notDeleted()
                ->find($line->managerEmployeeId)?->user
            : null;

        return collect([$this->company->user, $manager])
            ->filter()
            ->unique('id')
            ->values()
            ->all();
    }
}
