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
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RecoverSilentHarnessRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionPostMortemService;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningStep;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\Traits\AnnouncesPlanOutcome;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;

/**
 * Work a person asked for in a chat (research, a plan, a factory build) runs for many minutes, and the
 * chat stays silent until it ends, so a working agent and a stuck one look the same. After three silent
 * minutes the chat hears what is still running and for how long. The update is itself activity, so the
 * next one comes three minutes after it.
 *
 * "Running" is read off the run itself, never off the task row: a run whose Mac still answers every poll
 * can sit on a hung step for many minutes, and calling that "still working" is the lie this exists to stop.
 */
class PostStillWorkingUpdateJob implements ShouldQueue
{
    use AnnouncesPlanOutcome;
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const int SILENT_SECONDS = 180;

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
        $conversations = AgentConversation::query()->ofSession($this->session)->select('id');

        $last = AgentConversationMessage::query()
            ->whereIn('conversation_id', $conversations)
            ->max('created_at');

        return $last !== null && Carbon::parse($last)->lte(now()->subSeconds(self::SILENT_SECONDS));
    }

    /**
     * @param Collection<int, Plan> $plans
     */
    private function update(Collection $plans): string
    {
        $stalled = false;

        $lines = $plans->map(function (Plan $plan) use (&$stalled): string {
            $task = $this->workingTask($plan);
            $run = $task?->status === TaskStatusEnum::WAITING->value
                ? $task->children()->runningRecently()->latest('id')->first()
                : $task;
            $agent = $run?->agent?->name ?? $task?->agent?->name ?? $plan->agent?->name ?? 'An agent';
            $since = $run?->started_at ?? $run?->created_at;
            $minutes = $since !== null
                ? max(1, intdiv(now()->getTimestamp() - $since->getTimestamp(), 60))
                : null;

            $step = Str::trimToNull((string) $task?->title);
            $on = $step !== null ? ' on "' . $step . '"' : '';
            $soFar = $minutes !== null ? ' · ' . $minutes . ' min so far' : '';
            $runSession = $run !== null ? $this->sessionOf($run) : null;

            if ($runSession?->harnessStatus()->isWaitingOnAHuman()) {
                return sprintf(
                    '• %s: %s is waiting for your answer%s (the request is above)',
                    (string) $plan->title,
                    $agent,
                    $on
                );
            }

            if ($runSession !== null && ! $runSession->isProvisioned() && $runSession->launchStage() !== null) {
                return sprintf(
                    '• %s: %s is %s%s%s',
                    (string) $plan->title,
                    $agent,
                    $runSession->launchStage()->label(),
                    $on,
                    $soFar
                );
            }

            $running = $runSession !== null ? RunningStep::of($runSession) : null;

            if ($running !== null && ! $running->isHung()) {
                return sprintf(
                    '• %s: %s, %s %s%s%s',
                    (string) $plan->title,
                    $agent,
                    $running->activity,
                    $running->minutes() > 0 ? 'for ' . $running->minutes() . ' min' : 'just started',
                    $on,
                    $soFar
                );
            }

            $quiet = $runSession?->minutesSinceLastMessage();

            if ($quiet !== null && $quiet >= intdiv(self::SILENT_SECONDS, 60)) {
                if ($this->justToldToCarryOn($runSession)) {
                    return sprintf(
                        '• %s: %s was stuck for %d min%s · %s',
                        (string) $plan->title,
                        $agent,
                        $quiet,
                        $on,
                        $this->recoveryOf($runSession, $agent)
                    );
                }

                $stalled = true;

                return sprintf(
                    '• %s: %s has made no new step for %d min%s · %s',
                    (string) $plan->title,
                    $agent,
                    $quiet,
                    $on,
                    $this->recoveryOf($runSession, $agent)
                );
            }

            return sprintf(
                '• %s: %s %s%s',
                (string) $plan->title,
                $agent,
                $step !== null ? 'is on "' . $step . '"' : 'is working on it',
                $soFar,
            );
        });

        $header = $stalled
            ? "⚠️ Not moving right now. I'll tell you here when it moves again, is done, or is given up."
            : "⏳ Still working on it. I'll tell you here when it's done.";

        return $header . "\n" . $lines->implode("\n");
    }

    /**
     * A command still running is work, however long since the last step: a native build is one step of ten
     * minutes. Only an `execute` call past its limit is hung, and the silence guard cuts it.
     */
    private function sessionOf(Task $run): ?AgentTaskSession
    {
        /** @var AgentTaskSession|null */
        return AgentTaskSession::query()->forTask($run->getId())->latest('id')->first();
    }

    /** What the silence guard (`RecoverSilentHarnessRunAction`) has done about it, or will. */
    private function recoveryOf(AgentTaskSession $runSession, string $agent): string
    {
        return $this->unansweredNudgeAt($runSession) !== null
            ? 'its hung step was stopped and ' . $agent . ' was told to carry on; the run is given up if it does'
                . ' not answer within ' . RecoverSilentHarnessRunAction::ANSWER_AFTER_NUDGE_MINUTES . ' min'
            : 'the step is stopped at ' . SessionPostMortemService::WEDGED_AFTER_MINUTES . ' min with no step';
    }

    /**
     * The run's last step time moves only when the next poll reads the Mac, a minute apart, so right after
     * a nudge it still points at the hung step even when the agent already answered. Until the nudge is
     * as old as a silence, the run is recovering, not stuck.
     */
    private function justToldToCarryOn(AgentTaskSession $runSession): bool
    {
        $nudgedAt = $this->unansweredNudgeAt($runSession);

        return $nudgedAt !== null && AgentTaskSession::minutesSince($nudgedAt) < intdiv(self::SILENT_SECONDS, 60);
    }

    private function unansweredNudgeAt(AgentTaskSession $runSession): ?int
    {
        $nudgedAt = (int) $runSession->get(RecoverSilentHarnessRunAction::NUDGED_AT);

        return $nudgedAt > (int) $runSession->last_message_at ? $nudgedAt : null;
    }

    /** The step on this plan itself, never a sub-step under it. */
    private function workingTask(Plan $plan): ?Task
    {
        /** @var Task|null */
        return $plan->tasks()
            ->workingNow()
            ->orderByRaw('parent_task_id IS NOT NULL')
            ->orderBy('id')
            ->first();
    }
}
