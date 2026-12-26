<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentChannelActivity;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\Social\Messages\Models\Message;

/**
 * Tells the agent that asked for a plan that nothing on it is moving, when the worker left the plan open:
 * all that is left is blocked, or the worker's turn ended with the work not started.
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

    private const int NOTE_CHARS = 1500;
    private const int NOTES_LOOKBACK = 10;

    /**
     * The asker can send the work back and the worker stop again, which has no end of its own. Counted per
     * day, and from zero again once the plan moves forward (`Plan::limitsCountFrom()`).
     */
    private const int MAX_IDLE_REPORTS = 3;

    private const string WAKE_EVENT = 'plan.project_manager.wake_dispatched';
    private const string REASON_STUCK = 'stuck';
    private const string REASON_IDLE = 'idle';

    public int $uniqueFor = 600;

    /**
     * What the agent said when its reply is not on the plan's channel. Not promoted: a job queued before a
     * deploy carries none, and needs the default.
     */
    public ?string $reply = null;

    public function __construct(
        public readonly Plan $plan,
        public readonly Agent $creator,
        ?string $reply = null,
    ) {
        $this->reply = $reply;
        $this->onQueue('nervous-system-project');
    }

    public function uniqueId(): string
    {
        return (string) $this->plan->getId();
    }

    public static function schedule(Plan $plan, ?Agent $worker, ?string $reply = null): void
    {
        $creator = $plan->agentAwaitingIt();

        // `WakeAgentForPlanJob` already hands a factory agent's blocked tasks to the creator.
        if ($creator === null
            || ($worker !== null && ($creator->is($worker) || CodingChatSettingEnum::isEnabledFor($worker)))
        ) {
            return;
        }

        self::dispatch($plan, $creator, $reply)->delay(now()->addSeconds(self::DELAY_SECONDS));
    }

    /** An agent can end its turn with a question in a note, which notifies nobody and changes no status. */
    public static function scheduleIfLeftIdle(Plan $plan, Agent $worker, ?string $reply = null): void
    {
        // A copy: the plan can be reassigned mid-turn, and the caller still has to post as the agent that ran.
        $current = $plan->fresh();

        if ($current?->isIdle()) {
            self::schedule($current, $worker, $reply);
        }
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->plan->app);

        $plan = $this->plan->refresh();
        $project = $plan->project;
        $stuck = $plan->isStuck();

        if ($project === null || ! $this->creator->is_active || (! $stuck && ! $plan->isIdle())) {
            return;
        }

        $idleReports = $stuck ? 0 : self::idleReportsSince($plan, $plan->limitsCountFrom());

        if ($idleReports >= self::MAX_IDLE_REPORTS) {
            return;
        }

        WakeAgentForProjectJob::dispatch(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            $stuck
                ? $this->stuckFact($plan)
                : $this->idleFact($plan, isLast: $idleReports + 1 === self::MAX_IDLE_REPORTS),
            wakeAgent: $this->creator,
            aboutPlan: $plan,
            factSaysWhatToDo: ! $stuck,
        );

        // After the dispatch: a wake that never left must not count toward the daily limit.
        $plan->emitLedgerEvent(
            self::WAKE_EVENT,
            payload: [
                'project_id' => $project->getId(),
                'pm_agent_id' => $project->pmAgent?->getId(),
                'woken_agent_id' => $this->creator->getId(),
                'plan_status' => $plan->status,
                'reason' => $stuck ? self::REASON_STUCK : self::REASON_IDLE,
            ],
        );
    }

    /** From the writer: the wake this report sent can already be running. */
    public static function idleReportsSince(Plan $plan, CarbonInterface $since): int
    {
        return Event::query()
            ->useWritePdo()
            ->fromApp($plan->app)
            ->where('source_entity_type', Plan::class)
            ->where('source_entity_id', $plan->getId())
            ->where('occurred_at', '>=', $since)
            ->where('event_type', self::WAKE_EVENT)
            ->where('payload->reason', self::REASON_IDLE)
            ->count();
    }

    private function idleFact(Plan $plan, bool $isLast): string
    {
        $worker = $this->whoHoldsTheWork($plan);
        $note = $this->lastAgentNote($plan);

        return sprintf(
            'Plan %d ("%s"), worked by %s, has stopped: the turn ended with the work not started, and nothing is '
                . "running or booked to start it.\n%s\n"
                . 'The plan data in this message is newer than this note: if the work is moving again, reply '
                . WakeAgentForProjectJob::NO_UPDATE_SENTINEL . '. Otherwise read it with read_plan_activity. %s '
                . 'Never answer with a guess, and do not say it is still running.',
            $plan->getId(),
            (string) $plan->title,
            $worker,
            $note !== null
                ? "The last note an agent left on the plan, which was sent to nobody:\n" . $note
                : 'No agent left a note saying why.',
            $isLast
                ? 'It has stopped like this several times with nothing finished in between, so do not send it back '
                    . 'again: tell the person who asked for this work what was found and exactly what you need '
                    . 'from them.'
                : 'If you already know the answer, give it to ' . $worker . ' by @mention on the plan, or reassign the '
                    . 'work. If you do not, tell the person who asked for this work what was found and exactly what '
                    . 'you need from them.',
        );
    }

    /** Read when the report is sent: the work can change hands after the turn that left it. */
    private function whoHoldsTheWork(Plan $plan): string
    {
        $names = $plan->steps()
            ->open()
            ->with('agent')
            ->get()
            ->map(fn (Task $step): ?string => ($step->agent ?? $plan->agent)?->name)
            ->filter()
            ->unique();

        return $names->isNotEmpty() ? $names->implode(', ') : ($plan->agent?->name ?? 'its assignee');
    }

    private function lastAgentNote(Plan $plan): ?string
    {
        if ($this->reply !== null) {
            return Str::trimToNull(Str::limit($this->reply, self::NOTE_CHARS));
        }

        $note = $plan->recentActivityMessages(self::NOTES_LOOKBACK)->first(
            static fn (Message $message): bool => AgentChannelActivity::isAgentAuthored($message)
                && ! AgentChannelActivity::isCompactionNote($message)
        );

        return Str::trimToNull(Str::limit((string) $note?->contentText(), self::NOTE_CHARS));
    }

    private function stuckFact(Plan $plan): string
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
