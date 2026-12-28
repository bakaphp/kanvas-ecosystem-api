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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\Traits\AnnouncesPlanOutcome;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * Work a person asked for in a chat (research, a plan, a factory build) runs for many minutes, and the
 * chat stays silent until it ends, so a working agent and a stuck one look the same. After ten silent
 * minutes the chat hears what is still running, for how long and how far the plan is. The update is itself
 * activity, so the next one comes ten minutes after it.
 */
class PostStillWorkingUpdateJob implements ShouldQueue
{
    use AnnouncesPlanOutcome;
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const int SILENT_SECONDS = 600;

    public function __construct(
        public readonly Session $session,
    ) {
        $this->onQueue('agent-wakes');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->session->app);

        $plans = Plan::query()
            ->workingForAConversation()
            ->where('origin_session_id', $this->session->getId())
            ->orderBy('id')
            ->get();

        if ($plans->isEmpty() || ! $this->conversationIsSilent()) {
            return;
        }

        // Two sweeps can both find the chat silent before the first update has landed in it.
        if (! Cache::add('ns:still-working:' . $this->session->getId(), true, self::SILENT_SECONDS - 10)) {
            return;
        }

        $lines = $plans->map($this->planLine(...))->filter();

        if ($lines->isEmpty()) {
            return;
        }

        $this->alsoPostToOriginConversation(
            $plans->first(),
            "⏳ Still working on it. I'll tell you here when it's done.\n" . $lines->implode("\n"),
            'plan-progress',
            mention: false,
        );
    }

    /**
     * Read off the transcript, which is what the chat renders. A session with no transcript has nothing
     * an update could appear in, so it gets none.
     */
    private function conversationIsSilent(): bool
    {
        $last = AgentConversationMessage::query()->ofSession($this->session)->max('created_at');

        return $last !== null && Carbon::parse($last)->lte(now()->subSeconds(self::SILENT_SECONDS));
    }

    private function planLine(Plan $plan): ?string
    {
        $task = $this->workingTask($plan);

        if ($task === null) {
            return null;
        }

        $run = $task->status === TaskStatusEnum::WAITING->value
            ? $task->children()->runningRecently()->latest('id')->first()
            : $task;
        $agent = $run?->agent?->name ?? $task->agent?->name ?? $plan->agent?->name ?? 'An agent';
        $step = Str::trimToNull((string) $task->title);

        if ($run !== null && $this->waitsOnAPerson($run)) {
            return sprintf(
                '• %s: %s is waiting for your answer%s (the request is above)',
                (string) $plan->title,
                $agent,
                $step !== null ? ' on "' . $step . '"' : '',
            );
        }

        $call = McpAsyncJob::openFor($task);

        if ($call?->awaitsApproval()) {
            return $this->approvalLine($plan, $agent, $call);
        }

        $timed = $run ?? $task;
        $since = $timed->started_at ?? $timed->created_at;

        return sprintf(
            '• %s (%s): %s %s · %d min so far',
            (string) $plan->title,
            $plan->stepsDone(),
            $agent,
            $step !== null ? 'is on "' . $step . '"' : 'is working on it',
            max(1, intdiv(now()->getTimestamp() - $since->getTimestamp(), 60)),
        );
    }

    /** Said once: an approval can wait for days, and the approver already has the request. */
    private function approvalLine(Plan $plan, string $agent, McpAsyncJob $call): ?string
    {
        if (! Cache::add('ns:approval-said:' . $call->getId(), true, $call->expires_at)) {
            return null;
        }

        return sprintf(
            '• %s (%s): %s is waiting for a person to approve "%s"',
            (string) $plan->title,
            $plan->stepsDone(),
            $agent,
            Str::headline($call->start_tool),
        );
    }

    /** A run parked on a permission or a question is not working, and saying so hides the ask. */
    private function waitsOnAPerson(Task $run): bool
    {
        /** @var AgentTaskSession|null $session */
        $session = AgentTaskSession::query()->forTask($run->getId())->latest('id')->first();

        return $session?->harnessStatus()->isWaitingOnAHuman() ?? false;
    }

    /** The step on this plan itself, never a sub-step under it, and another agent's before the creator's own. */
    private function workingTask(Plan $plan): ?Task
    {
        /** @var Task|null */
        return $plan->tasks()
            ->workingNow()
            ->orderByRaw('parent_task_id IS NOT NULL')
            ->orderByRaw('COALESCE(agent_id, ?) = ?', [$plan->agent_id, $plan->created_by_agent_id])
            ->orderBy('id')
            ->first();
    }
}
