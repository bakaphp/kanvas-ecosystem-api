<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentTurnResponse;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\DispatchTaskBandAction;
use Kanvas\NervousSystem\Plan\Actions\PlanContinuationAction;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Plan\Actions\VerifyPlanAction;
use Kanvas\NervousSystem\Plan\DataTransferObject\ContinuationDecision;
use Kanvas\NervousSystem\Plan\Enums\ContinuationDecisionEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Support\PlanLoopSettings;
use Kanvas\NervousSystem\Project\Jobs\Traits\DrivesAgentWake;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\Social\Messages\Models\Message;

/**
 * Single entry point for waking the agent assigned to a Plan. Used by:
 *   - WakeAgentOnPlanChangeListener (plan created / approved)
 *   - ReplyToPlanCommentActivity (human comment on the Activities channel)
 *
 * Both paths land on the same per-plan Session so the agent's LLM context
 * is continuous across all wake-ups for the same plan.
 *
 * Emits two ledger events on success:
 *   plan.agent.invoked      — after the LLM call returns (carries duration_ms)
 *   plan.agent.replied      — after the reply is posted on the channel
 *
 * And one on failure:
 *   plan.agent.invocation_failed — when the agent turn throws
 */
class WakeAgentForPlanJob implements ShouldQueue
{
    use Dispatchable;
    use DrivesAgentWake;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string REASON_PLAN_ASSIGNED = 'plan_assigned';
    public const string REASON_COMMENT = 'comment';
    public const string REASON_APPROVED = 'approved';

    /**
     * A delegated task reached a terminal state. The completion rides `$userMessage` rather than
     * being left for the agent to diff out of its context bundle — `ProjectContextService::plans()`
     * is scoped `->open()`, so a plan that rolls up complete drops out entirely and the very fact
     * the agent needs is the one that vanishes.
     */
    public const string REASON_TASK_COMPLETED = 'task_completed';

    /**
     * A finished task was put back to `pending` — someone wants it done again, usually because the
     * first attempt failed for a reason that has since been fixed. Distinct from completion because
     * the instruction is the opposite: run the work, do not report and close out.
     */
    public const string REASON_TASK_REOPENED = 'task_reopened';

    /**
     * A task this plan's agent delegated from one of its own tasks has finished. The fact rides
     * `$userMessage`; the agent decides whether the parent task is now done, needs more, or is stuck.
     */
    public const string REASON_CHILD_OUTCOME = 'child_outcome';

    /**
     * GitHub reported something on a pull request a coding job of this plan opened: a review, a
     * comment, a failed check, a merge. The event rides `$userMessage`.
     */
    public const string REASON_PULL_REQUEST = 'pull_request';

    /**
     * One of the plan's coding runs is waiting on a question or a permission. The agent answers what the
     * task already settles; the person has been asked for the rest (`ChaseWaitingRunAction`).
     */
    public const string REASON_RUN_WAITING = 'run_waiting';

    /**
     * Reasons that carry something the agent must answer. The loop may not swallow these into a band
     * dispatch or a skipped wait: a person asked, or a result landed, and either needs the turn.
     *
     * @var list<string>
     */
    private const array REASONS_THAT_NEED_A_TURN = [
        self::REASON_COMMENT,
        self::REASON_CHILD_OUTCOME,
        self::REASON_PULL_REQUEST,
        self::REASON_RUN_WAITING,
    ];

    /** About one run in flight: settling the board around it would act before the run can go on. */
    private const array REASONS_ABOUT_ONE_RUN = [
        self::REASON_PULL_REQUEST,
        self::REASON_RUN_WAITING,
    ];

    /** Enough to see a board, short of pasting a long plan into every wake. */
    private const int INVENTORY_LIMIT = 30;

    public function __construct(
        public readonly Plan $plan,
        public readonly string $reason,
        public readonly ?string $userMessage = null,
    ) {
        $this->onQueue('agent-wakes');
    }

    /**
     * A pull request event or a waiting run is about one run: verifying or dispatching the plan around it
     * would settle the board before the agent has read what the reviewer, CI or the run said. A spent budget
     * still stops it.
     */
    private function decision(Agent $agent): ?ContinuationDecision
    {
        if (! PlanLoopSettings::continuationEnabled($agent)) {
            return null;
        }

        $decision = new PlanContinuationAction($this->plan)->execute();
        $aboutOneRun = in_array($this->reason, self::REASONS_ABOUT_ONE_RUN, true) || $this->approvesACodingPlan();

        return $aboutOneRun && $decision->verdict !== ContinuationDecisionEnum::ABANDON ? null : $decision;
    }

    public function handle(): void
    {
        // Reset Bouncer scope + app to this plan's app — else the agent/channel Role lookups
        // throw ModelNotFoundException under a leaked worker scope.
        $this->overwriteAppService($this->plan->app);

        $agent = $this->plan->agent;
        $owner = $this->plan->user ?? $agent?->user;

        if ($agent === null || $owner === null) {
            return;
        }

        if ($this->isALateReset()) {
            $this->plan->emitLedgerEvent(
                'plan.agent.wake_skipped',
                payload: ['agent_id' => $agent->getId(), 'reason' => $this->reason],
            );

            return;
        }

        // A factory agent has no model of its own to own a plan with: the chat kernel would type this
        // wake into its opencode session, in its default checkout, as if a person had asked for it.
        if (CodingChatSettingEnum::isEnabledFor($agent)) {
            $this->tellWhoeverAskedForThePlan();

            return;
        }

        $session = $this->resolveSession();

        // Counted before the turn, not after: a turn that crashes still consumed a re-entry, and a
        // plan that crashes every time is exactly what the budget exists to stop.
        $this->plan->increment('wake_count');
        $this->plan->refresh();

        $decision = $this->decision($agent);

        if ($decision !== null) {
            $this->plan->emitLedgerEvent('plan.continuation.decided', payload: $decision->toLedgerPayload());

            // DISPATCH and VERIFY are the two verdicts the loop can act on by itself; the rest are
            // states a human or the agent's own reply resolves. Acting here rather than asking the
            // agent to is the difference between a decision and a suggestion. A child's outcome is
            // the exception: the parent task is open again and dispatching a band around it would
            // leave the result nobody has read.
            if ($decision->verdict === ContinuationDecisionEnum::DISPATCH && $this->reason !== self::REASON_CHILD_OUTCOME) {
                $band = new DispatchTaskBandAction($this->plan)->execute();

                // The band's workers ARE the assignees, so continuing this turn would put the plan's
                // own agent on their tasks in parallel. The batch wakes it again when they finish.
                // Guarded on the count: a band that dispatched nothing leaves this turn the only one
                // that can move the plan.
                if ($band['dispatched'] > 0) {
                    return;
                }
            }

            if ($decision->verdict === ContinuationDecisionEnum::VERIFY) {
                new VerifyPlanAction($this->plan)->execute();

                // Verification settles the plan itself — DONE on a pass, BLOCKED on anything else — so
                // there is nothing left for this turn to tell the agent to do.
                return;
            }

            // A wait with a booked wake needs no turn: the agent would only say "still waiting", paid.
            // A person writing on the plan, or a delegated result arriving, is the exception. The
            // re-entry is handed back because no turn ran.
            if ($decision->verdict === ContinuationDecisionEnum::WAIT
                && ! in_array($this->reason, self::REASONS_THAT_NEED_A_TURN, true)
            ) {
                $this->plan->decrement('wake_count');

                return;
            }
        }

        $failurePayload = [
            'agent_id' => $this->plan->agent_id,
            'session_id' => $session->getId(),
            'reason' => $this->reason,
        ];

        $wake = $this->runAgentWake(
            $agent,
            $session,
            $owner,
            $this->buildMessage($decision),
            $this->plan,
            'plan.agent',
            $failurePayload,
        );

        if ($wake === null) {
            $this->plan->decrement('wake_count');

            return;
        }

        [$response, $durationMs] = $wake;

        $this->plan->emitLedgerEvent(
            'plan.agent.invoked',
            payload: $failurePayload + ['response_length' => strlen($response)],
            durationMs: $durationMs,
        );

        ReportStuckPlanJob::scheduleIfLeftIdle($this->plan, $agent);

        // Silence is a valid answer to a waiting run the agent cannot settle; posting the sentinel would
        // put a bare NO_UPDATE on the board.
        if (AgentTurnResponse::isNoOp($response)) {
            return;
        }

        $reply = $this->postReplyOnActivitiesChannel($response);

        if ($reply !== null) {
            $this->plan->emitLedgerEvent(
                'plan.agent.replied',
                payload: [
                    'agent_id' => $this->plan->agent_id,
                    'message_id' => $reply->id,
                    'message_uuid' => $reply->uuid,
                ],
            );
        }
    }

    /**
     * The task that was sent back is already being worked, or done: "run it again" would start it twice.
     * On the writer, since the reset may be from a moment ago.
     */
    private function isALateReset(): bool
    {
        return $this->reason === self::REASON_TASK_REOPENED
            && ! $this->plan->tasks()
                ->useWritePdo()
                ->where('status', TaskStatusEnum::PENDING->value)
                ->exists();
    }

    /**
     * The fact a factory-owned plan cannot act on (a task finished, a person commented) goes to the agent
     * that created the plan, which is the one deciding its next step. Nothing to forward wakes nobody.
     */
    private function tellWhoeverAskedForThePlan(): void
    {
        $creator = $this->plan->createdByAgent;
        $project = $this->plan->project;

        if ($this->userMessage === null
            || $project === null
            || $creator === null
            || ! $creator->is_active
            || $creator->is($this->plan->agent)
            || CodingChatSettingEnum::isEnabledFor($creator)
        ) {
            return;
        }

        // The last task finishing is reported by WakeProjectManagerOnPlanOutcomeListener, into the
        // conversation the plan was asked in; forwarding it too would wake the creator twice.
        if ($this->reason === self::REASON_TASK_COMPLETED && $this->plan->everyTaskFinished()) {
            return;
        }

        WakeAgentForProjectJob::dispatch(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            sprintf(
                'On plan %d ("%s"), worked by %s in the factory: %s Read the task with get_nervous_system_task '
                . 'before you report anything or hand out the next step; its result and any blocker are recorded there.',
                $this->plan->getId(),
                (string) $this->plan->title,
                (string) $this->plan->agent?->name,
                $this->userMessage,
            ),
            wakeAgent: $creator,
        );
    }

    /**
     * Keyed on the PLAN alone, deliberately: every wake reason for a plan shares one continuous LLM
     * thread. (The worker path keys per-agent instead, so a reassigned plan does not inherit its
     * predecessor's "I am blocked" thread.)
     */
    protected function resolveSession(): Session
    {
        $owner = $this->plan->user ?? $this->plan->agent?->user;

        return Session::firstOrCreateForEntity(
            $this->plan,
            create: [
                'agents_id' => $this->plan->agent_id,
                'user' => $owner !== null ? [
                    'id' => $owner->getId(),
                    'name' => trim(($owner->firstname ?? '') . ' ' . ($owner->lastname ?? '')),
                    'email' => $owner->email ?? null,
                ] : [],
            ],
        );
    }

    /**
     * What is already on the board, named.
     *
     * Without it an agent re-decomposes work it cannot see: one plan filed "Count leads missing email"
     * and "Audit leads missing email" as separate tasks. Re-wording is how a duplicate escapes a title
     * check, so the fix is showing the board rather than policing the writes.
     *
     * Blocked reasons are included because a task blocked for a missing tool will block again.
     */
    private function taskInventory(): string
    {
        $tasks = $this->plan->tasks()
            ->where('is_deleted', 0)
            ->orderBy('sequence')
            ->orderBy('id')
            ->limit(self::INVENTORY_LIMIT)
            ->get();

        if ($tasks->isEmpty()) {
            return '';
        }

        $lines = $tasks->map(static function (Task $task): string {
            $line = sprintf('  #%d seq=%d [%s] %s', $task->getId(), $task->sequence, $task->status, $task->title);

            return $task->blocked_reason !== null && $task->blocked_reason !== ''
                ? $line . ' — blocked: ' . Str::limit($task->blocked_reason, 160)
                : $line;
        })->implode("\n");

        return sprintf(
            "\nTasks already on this plan — do NOT create these again, in any wording:\n%s\n",
            $lines,
        );
    }

    protected function buildMessage(?ContinuationDecision $decision = null): string
    {
        // When the loop is on, the verdict IS the instruction. The prose branches below stay for
        // agents that have not been switched over — running both would give the agent two sets of
        // orders, which is how it ends up following neither.
        if ($decision !== null) {
            $header = sprintf(
                '[NS:continuation] plan_id=%d plan_uuid=%s verdict=%s',
                $this->plan->id,
                $this->plan->uuid,
                $decision->verdict->value,
            );

            $state = sprintf(
                "Plan state: %s\n%s%s",
                $decision->reason,
                $this->taskInventory(),
                $decision->verdict->instruction(),
            );

            // A human comment is a question addressed to the agent, so it leads. Putting the verdict
            // first would have the agent answer the board instead of the person who just asked it
            // something — the state is context for the reply, not a replacement for it.
            if ($this->reason === self::REASON_COMMENT && $this->userMessage !== null && $this->userMessage !== '') {
                return sprintf("%s\n\n%s\n\n---\n%s", $header, $this->userMessage, $state);
            }

            return $this->userMessage !== null && $this->userMessage !== ''
                ? sprintf("%s\n\n%s\n\nWhat just happened: %s", $header, $state, $this->userMessage)
                : sprintf("%s\n\n%s", $header, $state);
        }

        if ($this->reason === self::REASON_COMMENT) {
            return sprintf(
                "[NS:plan_comment] plan_id=%d plan_uuid=%s\n\n%s",
                $this->plan->id,
                $this->plan->uuid,
                (string) $this->userMessage,
            );
        }

        if ($this->reason === self::REASON_TASK_REOPENED) {
            return sprintf(
                "[NS:task_reopened] plan_id=%d plan_uuid=%s\n\n%s\n\n"
                . 'A task on this plan was reset to pending, which means someone wants it RUN AGAIN — '
                . 'whatever blocked it the first time is expected to be fixed now. Do the work or '
                . 'dispatch it to the assignee. Do not report it as already finished, and do not wait '
                . 'for anything else to pick it up: nothing else will.',
                $this->plan->id,
                $this->plan->uuid,
                (string) $this->userMessage,
            );
        }

        if ($this->reason === self::REASON_CHILD_OUTCOME) {
            return sprintf(
                "[NS:child_outcome] plan_id=%d plan_uuid=%s\n\n%s\n\n"
                . 'Work you delegated from one of your tasks has finished and that task is open again. '
                . 'Decide what it means for the task you delegated from: if this completes it, mark it '
                . 'done with the result; if more is needed, dispatch or add exactly that; if it failed '
                . 'in a way you cannot fix, mark it blocked with the reason. Do not re-dispatch the same '
                . 'work and do not report it as finished before the parent task is.',
                $this->plan->id,
                $this->plan->uuid,
                (string) $this->userMessage,
            );
        }

        if ($this->reason === self::REASON_PULL_REQUEST) {
            return sprintf(
                "[NS:pull_request] plan_id=%d plan_uuid=%s\n\n%s\n\n"
                . 'GitHub reported this on a pull request one of your coding jobs opened. Read it in full with '
                . 'read_coding_pull_request_feedback before acting. If it asks for a change or a check failed, '
                . 'fix it with continue_self_hosted_coding_job on that job, so the same pull request gets the '
                . 'commits, then answer the reviewer once with reply_to_coding_pull_request. If it was merged or '
                . 'closed, report it to whoever asked. Never start a new job for the same pull request.',
                $this->plan->id,
                $this->plan->uuid,
                (string) $this->userMessage,
            );
        }

        if ($this->reason === self::REASON_RUN_WAITING) {
            return sprintf(
                "[NS:run_waiting] plan_id=%d plan_uuid=%s\n\n%s\n\n"
                . 'The person who asked is asked this too: a question already, a permission in a minute if you '
                . 'have not answered it. If the task you dispatched, or what they agreed with you, already answers '
                . 'it, answer it now with '
                . 'answer_self_hosted_coding_question or answer_self_hosted_coding_permission, then say in one line '
                . 'what you decided and why. A permission for a command the task plainly needs is "once"; never '
                . '"always" unless a person said so. If it is a real decision you do not have, do not guess and do '
                . 'not ask again: reply with only ' . AgentTurnResponse::NO_UPDATE . ' and wait for their answer.',
                $this->plan->id,
                $this->plan->uuid,
                (string) $this->userMessage,
            );
        }

        if ($this->reason === self::REASON_TASK_COMPLETED) {
            return sprintf(
                "[NS:task_completed] plan_id=%d plan_uuid=%s\n\n%s\n\n"
                . 'Follow up on this: report it to whoever asked, assign any review or next step, '
                . 'and close the plan if the work is finished.',
                $this->plan->id,
                $this->plan->uuid,
                (string) $this->userMessage,
            );
        }

        if ($this->approvesACodingPlan()) {
            $job = $this->plan->tasks()->value('id');

            return sprintf(
                "[NS:coding_plan_approved] plan_id=%d plan_uuid=%s\n\n"
                . 'The person approved the plan your plan run (job %d) wrote.%s Start the build now with '
                . 'dispatch_self_hosted_coding_task: the same repository and the original request as the task, '
                . 'and approved_plan_of=%d, which adds the approved plan to the brief; anything they added when '
                . 'approving goes in the task too. Then tell them in one line that the build started from their '
                . 'approved plan.',
                $this->plan->id,
                $this->plan->uuid,
                (int) $job,
                $this->plan->review_outcome !== null && $this->plan->review_outcome !== ''
                    ? ' They said: ' . $this->plan->review_outcome . '.'
                    : '',
                (int) $job,
            );
        }

        if ($this->reason === self::REASON_APPROVED) {
            $reviewerNote = $this->plan->review_outcome !== null && $this->plan->review_outcome !== ''
                ? "Reviewer note: {$this->plan->review_outcome}\n"
                : '';

            return sprintf(
                "[NS:plan_approved] plan_id=%d plan_uuid=%s\n\n"
                . 'Your plan has been approved by the human reviewer. '
                . 'Resume execution. Use the nervous-system-working skill '
                . "to refresh plan context if you need to, then continue the work.\n\n"
                // Its own history still says "waiting on approval", so without this it re-blocks on
                // the condition that just cleared and the loop stops again on the next verdict.
                . 'ANY TASK YOU BLOCKED WAITING FOR THIS APPROVAL IS ALREADY BACK TO pending — the '
                . 'approval you were waiting for is the one that just arrived. Do NOT re-block for it '
                . "and do not ask for it again; pick the work up and do it.\n\n"
                . "Title: %s\n%s%s",
                $this->plan->id,
                $this->plan->uuid,
                $this->plan->title,
                $reviewerNote,
                $this->plan->description !== null && $this->plan->description !== ''
                    ? "Description: {$this->plan->description}"
                    : '',
            );
        }

        return sprintf(
            "[NS:plan_assigned] reason=%s plan_id=%d plan_uuid=%s\n\n"
            . 'A plan has been assigned to you. Use the nervous-system-working '
            . 'skill to fetch its full context, plan the work, and execute. '
            . "Report progress on the Activities channel.\n\n"
            . "Title: %s\n%s",
            $this->reason,
            $this->plan->id,
            $this->plan->uuid,
            $this->plan->title,
            $this->plan->description !== null && $this->plan->description !== ''
                ? "Description: {$this->plan->description}"
                : '',
        );
    }

    /**
     * A plan run's plan was approved: the build is the next step, so the plan loop must not settle a
     * board whose only task is waiting on exactly that build.
     */
    private function approvesACodingPlan(): bool
    {
        return $this->reason === self::REASON_APPROVED
            && $this->plan->plan_type === DispatchHarnessTaskAction::PLAN_TYPE
            && AgentTaskSession::isPlanRun($this->plan);
    }

    protected function postReplyOnActivitiesChannel(string $response): ?Message
    {
        return new PostPlanActivityMessageAction(
            $this->plan,
            $response,
            author: $this->plan->agent?->user,
        )->execute();
    }
}
