<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;

/**
 * Tells the agent that asked for a plan that nothing on it can move, when the worker left the plan open.
 *
 * Delayed and checked again when it runs: a worker often blocks the plan, or takes the task back, right
 * after blocking the task. The plan's own block already reaches the creator and the person, once.
 */
class ReportStuckPlanJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const int DELAY_SECONDS = 60;

    /** The rest are read from the plan; the wake's text must not grow with it. */
    private const int REASON_TASKS = 5;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly Plan $plan,
        public readonly Agent $creator,
    ) {
        $this->onQueue('nervous-system-project');
    }

    public function uniqueId(): string
    {
        return (string) $this->plan->getId();
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->plan->app);

        $plan = $this->plan->refresh();
        $project = $plan->project;

        if ($project === null || ! $this->creator->is_active || ! $plan->isStuck()) {
            return;
        }

        $plan->emitLedgerEvent(
            'plan.project_manager.wake_dispatched',
            payload: [
                'project_id' => $project->getId(),
                'pm_agent_id' => $project->pmAgent?->getId(),
                'woken_agent_id' => $this->creator->getId(),
                'plan_status' => $plan->status,
                'reason' => 'stuck',
            ],
        );

        WakeAgentForProjectJob::dispatch(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            $this->fact($plan),
            wakeAgent: $this->creator,
            aboutPlan: $plan,
        );
    }

    private function fact(Plan $plan): string
    {
        $blocked = $plan->blockedSteps()
            ->orderBy('sequence')
            ->orderBy('id')
            ->limit(self::REASON_TASKS)
            ->get()
            ->map(static fn (Task $task): string => sprintf(
                '- Task %d ("%s"): %s',
                $task->getId(),
                Str::limit((string) $task->title, 60),
                Str::limit(Str::trimToNull($task->blocked_reason) ?? 'no reason was recorded', 500),
            ))
            ->implode("\n");

        return sprintf(
            "Plan %d (\"%s\"), worked by %s, is stuck: every task left on it is blocked, or waits for one that is, and the plan is still open.\n%s\n"
                . 'The plan data in this message is newer than this note: if a task is moving again, reply '
                . WakeAgentForProjectJob::NO_UPDATE_SENTINEL . '. Otherwise read it with read_plan_activity. Clear what you can yourself, by answering it, reassigning it or '
                . 'changing the task; for the rest, tell the person who asked for this work what stopped it and '
                . 'exactly what you need from them. Do not say it is still running.',
            $plan->getId(),
            (string) $plan->title,
            $plan->agent?->name ?? 'its assignee',
            $blocked,
        );
    }
}
