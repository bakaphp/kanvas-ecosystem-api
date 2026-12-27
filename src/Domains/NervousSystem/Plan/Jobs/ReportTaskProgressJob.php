<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskProgressEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\Traits\AnnouncesPlanOutcome;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Support\AnsweringTurn;
use Throwable;

/**
 * The agent that handed a task to another hears each step of it where the work was asked for: started,
 * working on the factory Mac, waiting for the Mac, could not start. With only the end, a launch stuck
 * behind another run reads exactly like one that is working.
 *
 * A line in the conversation, not a turn: it lands in the orchestrator's transcript, so its next turn
 * knows, and the person reads it there. Acting on a failure stays with the blocked-task wake.
 */
class ReportTaskProgressJob implements ShouldQueue
{
    use AnnouncesPlanOutcome;
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Task $task,
        public readonly TaskProgressEnum $progress,
        public readonly string $line,
    ) {
        $this->onQueue('agent-wakes');
    }

    /**
     * `$run` is the factory run the line is about: each run is said once, the task's start once per start.
     * Best-effort: the launch or the worker that calls it must not stop over a progress line.
     */
    public static function tell(
        Task $task,
        TaskProgressEnum $progress,
        string $line,
        ?AgentTaskSession $run = null
    ): void {
        try {
            if (! self::isReported($task)) {
                return;
            }

            $key = 'ns:task-progress:' . $progress->value . ':' . $task->getId() . ':' . ($run?->getId() ?? 0);

            if (! Cache::add($key, true, $progress->onceEverySeconds())) {
                return;
            }

            self::dispatch($task, $progress, $progress->icon() . ' ' . $line);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A step that finished with more to go, or stopped. The last one is left to the report on the whole plan,
     * and factory work says its own failures. Best-effort: the status change it follows is already saved.
     */
    public static function tellItEnded(Task $task): void
    {
        try {
            $progress = match ($task->status) {
                TaskStatusEnum::DONE->value => TaskProgressEnum::FINISHED,
                TaskStatusEnum::BLOCKED->value => TaskProgressEnum::BLOCKED,
                default => null,
            };

            if ($progress === null
                || $task->parent_task_id !== null
                || ! self::isReported($task)
                || $task->plan->everyTaskFinished()
                || AnsweringTurn::tellsTheAskerOf($task->plan, $task->plan->createdByAgent)
                || ($progress === TaskProgressEnum::BLOCKED && $task->runsInFactory())
            ) {
                return;
            }

            $worker = $task->agent?->name ?? $task->plan->agent?->name ?? 'An agent';

            self::tell(
                $task,
                $progress,
                $progress === TaskProgressEnum::FINISHED
                    ? sprintf('%s finished "%s" · %s.', $worker, (string) $task->title, $task->plan->stepsDone())
                    : sprintf(
                        '%s is stuck on "%s": %s',
                        $worker,
                        (string) $task->title,
                        Str::limit(Str::trimToNull($task->blocked_reason) ?? 'no reason was given', 200),
                    ),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A task another agent handed over from a conversation. A run under a task is said through that task,
     * and an agent working its own plan already knows. A sub-task counts when someone else works it: a
     * question a PM puts to the factory in the middle of the person's request is work they wait on.
     */
    public static function isReported(Task $task): bool
    {
        $plan = $task->plan;
        $creator = $plan?->createdByAgent;
        $worker = $task->agent ?? $plan?->agent;

        if ($plan === null || $worker === null || $creator === null || $plan->origin_session_id === null) {
            return false;
        }

        $stepOfTheHoldersOwnWork = $task->parent !== null && $worker->is($task->parent->agent ?? $plan->agent);

        return ! $stepOfTheHoldersOwnWork
            && $creator->is_active
            && ! $creator->is($worker)
            && ! CodingChatSettingEnum::isEnabledFor($creator)
            && $plan->app instanceof Apps
            && $plan->app->getBool(AgentRunConfigurationEnum::TASK_PROGRESS_UPDATES->value);
    }

    public function handle(): void
    {
        $plan = $this->task->plan;
        $this->overwriteAppService($plan->app);

        $this->alsoPostToOriginConversation(
            $plan,
            $this->line,
            'task-progress',
            mention: false
        );

        $this->task->emitLedgerEvent('plan.task.progress_reported', payload: [
            'task_id' => $this->task->getId(),
            'plan_id' => $plan->getId(),
            'progress' => $this->progress->value,
            'reported_to_agent_id' => $plan->created_by_agent_id,
        ]);
    }
}
