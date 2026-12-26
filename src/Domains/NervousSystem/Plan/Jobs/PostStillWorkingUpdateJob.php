<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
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

        $this->alsoPostToOriginConversation(
            $plans->first(),
            $this->update($plans),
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

    /**
     * @param Collection<int, Plan> $plans
     */
    private function update(Collection $plans): string
    {
        $lines = $plans->map(function (Plan $plan): string {
            $task = $this->workingTask($plan);
            $run = $task?->status === TaskStatusEnum::WAITING->value
                ? $task->children()->runningRecently()->latest('id')->first()
                : $task;
            $agent = $run?->agent?->name ?? $task?->agent?->name ?? $plan->agent?->name ?? 'An agent';
            $timed = $run ?? $task;
            $since = $timed?->started_at ?? $timed?->created_at;
            $minutes = $since !== null
                ? max(1, intdiv(now()->getTimestamp() - $since->getTimestamp(), 60))
                : null;

            $step = Str::trimToNull((string) $task?->title);

            if ($run !== null && $this->waitsOnAPerson($run)) {
                return sprintf(
                    '• %s: %s is waiting for your answer%s (the request is above)',
                    (string) $plan->title,
                    $agent,
                    $step !== null ? ' on "' . $step . '"' : '',
                );
            }

            $approval = $task !== null ? McpAsyncJob::openFor($task) : null;

            if ($approval?->awaitsApproval()) {
                return sprintf(
                    '• %s (%s): %s is waiting for a person to approve "%s"',
                    (string) $plan->title,
                    $plan->stepsDone(),
                    $agent,
                    Str::headline($approval->start_tool),
                );
            }

            return sprintf(
                '• %s (%s): %s %s%s',
                (string) $plan->title,
                $plan->stepsDone(),
                $agent,
                $step !== null ? 'is on "' . $step . '"' : 'is working on it',
                $minutes !== null ? ' · ' . $minutes . ' min so far' : '',
            );
        });

        return "⏳ Still working on it. I'll tell you here when it's done.\n" . $lines->implode("\n");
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
