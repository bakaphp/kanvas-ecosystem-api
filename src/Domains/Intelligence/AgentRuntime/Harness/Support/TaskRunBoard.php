<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Project\Support\ProjectBoardColumns;

/**
 * Where a factory task run's work sits on its project's board. A run waiting for its agent is still an
 * active plan underneath (the PM, the pollers and the still-working update read it as such); only its card
 * moves, to the board's to-do column, and back to in-progress when the run starts. Its status moving to
 * done or blocked re-files the card through the plan observer as for any plan.
 */
final class TaskRunBoard
{
    public static function queued(AgentTaskSession $run): void
    {
        foreach (self::plansOf($run) as $plan) {
            // The step's plan also holds other steps: one of them running keeps the card in progress.
            if (! self::hasRunningWork($plan)) {
                self::place($plan, PlanStatusEnum::DRAFT);
            }
        }
    }

    public static function started(AgentTaskSession $run): void
    {
        foreach (self::plansOf($run) as $plan) {
            self::place($plan, PlanStatusEnum::ACTIVE);
        }
    }

    /**
     * The run's own plan and the plan of the step it works.
     *
     * @return list<Plan>
     */
    private static function plansOf(AgentTaskSession $run): array
    {
        return array_values(array_filter(
            [$run->task?->plan, $run->task?->parent?->plan],
            static fn (?Plan $plan): bool => $plan !== null
                && $plan->project !== null
                && $plan->status === PlanStatusEnum::ACTIVE->value
        ));
    }

    private static function hasRunningWork(Plan $plan): bool
    {
        return AgentTaskSession::query()
            ->live()
            ->whereNotNull('endpoint')
            ->whereHas(
                'task',
                fn (Builder $task): Builder => $task->where(
                    fn (Builder $inPlan): Builder => $inPlan->where('plan_id', $plan->getId())
                        ->orWhereHas(
                            'parent',
                            fn (Builder $parent): Builder => $parent->where('plan_id', $plan->getId())
                        )
                )
            )
            ->exists();
    }

    private static function place(Plan $plan, PlanStatusEnum $column): void
    {
        $key = new ProjectBoardColumns()->keyForStatus($plan->project, $column->value);

        if ($key === null || $plan->board_column_key === $key) {
            return;
        }

        $plan->board_column_key = $key;
        $plan->saveOrFail();
    }
}
