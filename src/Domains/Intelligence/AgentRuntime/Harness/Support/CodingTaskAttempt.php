<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use Throwable;

/**
 * Whether an Engineer tried a repository task since it was last handed over. Without this it blocks new
 * work on an error it remembers from an earlier job, after whatever caused that error was fixed.
 */
final class CodingTaskAttempt
{
    public const string REFUSED_EVENT = 'coding.job.refused';

    /**
     * Why this task cannot be called blocked yet, or null when it can.
     *
     * @param Agent|null $blocker who wants to block it, when that is not the agent working it
     */
    public static function missingReason(Task $task, ?Agent $blocker = null): ?string
    {
        $agent = $task->agent ?? $task->plan?->agent;

        if ($agent === null
            || ! is_a((string) $agent->type?->handler, SelfHostedProgrammingAgent::class, true)
            || CodingChatSettingEnum::runsTaskInFactory($agent, $task->fullText())
        ) {
            return null;
        }

        try {
            $repo = TaskDirectives::repo($task->fullText());
        } catch (ValidationException) {
            return null;
        }

        if ($repo === null
            || self::wasTried($task, $agent)
            || self::cameBackToItsCreator($task, $agent, $blocker)
        ) {
            return null;
        }

        return sprintf(
            'Task #%d works in the repository "%s" and %s has not started a coding job for it since it was handed over.',
            $task->getId(),
            $repo,
            $agent->name,
        );
    }

    /** A job Kanvas would not start is a real attempt: the refusal is a current reason to block. */
    public static function recordRefusal(Agent $agent, ?Task $task, Throwable $reason): void
    {
        try {
            new AppendEventAction(new EventData(
                app: $agent->app,
                company: $agent->company,
                sourceDomain: 'NervousSystem',
                eventType: self::REFUSED_EVENT,
                status: EventStatusEnum::ERROR,
                sourceEntityType: Agent::class,
                sourceEntityId: $agent->getId(),
                actorType: 'Agent',
                actorId: $agent->getId(),
                payload: ['task_id' => $task?->getId()],
                error: ['class' => $reason::class],
                occurredAt: Carbon::now(),
            ))->execute();
        } catch (Throwable $e) {
            // The caller is about to rethrow why the job was refused; that is the error its reader needs.
            report($e);
        }
    }

    private static function wasTried(Task $task, Agent $agent): bool
    {
        $since = self::handedOverAt($task);

        // A job asked for in a chat has no parent task, so it counts for whichever task the agent holds.
        // The writer, because the job or the refusal may be from a moment ago in this same turn.
        $started = AgentTaskSession::query()
            ->useWritePdo()
            ->fromApp($task->app)
            ->fromCompany($task->company)
            ->where('agent_id', $agent->getId())
            ->where('created_at', '>=', $since)
            ->whereHas(
                'task',
                fn (Builder $job): Builder => $job->where(
                    fn (Builder $q): Builder => $q
                        ->whereNull('parent_task_id')
                        ->orWhere('parent_task_id', $task->getId())
                )
            )
            ->exists();

        return $started || self::events($task, $agent, self::REFUSED_EVENT)
            ->where('occurred_at', '>=', $since)
            ->get(['id', 'payload'])
            ->contains(
                fn (Event $refusal): bool => in_array($refusal->payload['task_id'] ?? null, [null, $task->getId()], true)
            );
    }

    /**
     * The worker looked, found nothing to code and stopped, and the agent that asked for the work has been
     * told: the call is that agent's now, and no job would change it.
     */
    private static function cameBackToItsCreator(Task $task, Agent $worker, ?Agent $blocker): bool
    {
        $plan = $task->plan;

        return $plan !== null
            && $blocker !== null
            && ! $blocker->is($worker)
            && $blocker->is($plan->agentAwaitingIt())
            && ReportStuckPlanJob::idleReportsSince($plan, self::handedOverAt($task)) > 0;
    }

    /** Going back to pending is what asks for the work again. */
    private static function handedOverAt(Task $task): Carbon
    {
        $reset = self::events($task, $task, 'plan.task.reset')->max('occurred_at');

        return $reset !== null ? Carbon::parse($reset)->startOfSecond() : $task->created_at;
    }

    /**
     * @return Builder<Event>
     */
    private static function events(Task $task, Task|Agent $about, string $type): Builder
    {
        return Event::query()
            ->useWritePdo()
            ->fromApp($task->app)
            ->fromCompany($task->company)
            ->where('source_entity_type', $about::class)
            ->where('source_entity_id', $about->getId())
            ->where('event_type', $type);
    }
}
