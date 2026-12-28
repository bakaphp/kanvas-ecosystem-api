<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;
use Kanvas\Approvals\Actions\CancelApprovalAction;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ChaseWaitingRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\CloseCodingChatAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ContinueAfterModelLimitAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DeliverCodingChatTurnAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DeliverSessionFilesAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DeliverUnreviewedWorkAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\LearnFromStoppedRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\PostCodingChatProgressAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RecoverSilentHarnessRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RequestSessionExtensionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ReviewBeforePushAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionCostService;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionPostMortemService;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessSessionLock;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\RunningTurnStatus;
use Throwable;

/**
 * Follows one session to a terminal state.
 *
 * Re-dispatches itself rather than looping, so a wedged harness cannot hold a worker. About sixty
 * seconds between ticks (a chat turn's are aligned to its minutes): nothing is lost in the gap because
 * the cursor is the harness's own durable event sequence, and in SSH mode every tick costs a handshake.
 */
class PollHarnessSessionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const int POLL_INTERVAL_SECONDS = 60;

    /** A person is watching an attended job, so each note reaches them within seconds, not a minute. */
    public const int ATTENDED_POLL_INTERVAL_SECONDS = 10;
    public const int EXTENSION_WAIT_MINUTES = 30;
    /** How long an approved request may take to flip the session back before the resume is judged failed. */
    private const int RESUME_GRACE_MINUTES = 2;
    private const int CHAT_STOP_GRACE_TICKS = 5;

    private const int BUSY_RETRY_SECONDS = 5;

    /** Events of one moment (a permission, then the turn's end) coalesce into one nudge. */
    private const int NUDGE_DELAY_SECONDS = 2;
    private const int NUDGE_RETRIES = 3;

    /**
     * One extra tick because the runtime just said something changed (a question, a permission, the end of
     * the turn). It never schedules the next tick and never counts toward the time limit: the regular chain
     * still owns both. On a nudge, `attempt` counts its retries while another tick holds the lock.
     *
     * A declared default, not a promoted one: a job queued before this property existed is restored without
     * it, and only a declared default survives that.
     */
    public bool $nudge = false;

    public function __construct(
        public readonly Apps $app,
        public readonly int $sessionId,
        public readonly int $attempt = 1,
        bool $nudge = false,
    ) {
        $this->nudge = $nudge;
        $this->onQueue('coding');
    }

    public static function nudge(Apps $app, int $sessionId): void
    {
        if (! Cache::add('harness-poll-nudge:' . $sessionId, true, self::NUDGE_DELAY_SECONDS)) {
            return;
        }

        self::dispatch($app, $sessionId, nudge: true)->delay(now()->addSeconds(self::NUDGE_DELAY_SECONDS));
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $session = AgentTaskSession::findInApp($this->sessionId, $this->app);

        // A chat delivers its turn on an idle tick, and a nudge beside the chain would deliver it twice.
        if ($session === null || ! $session->isLive() || ($this->nudge && $session->isChat())) {
            return;
        }

        $lock = HarnessSessionLock::for($this->sessionId);

        if (! $lock->get()) {
            // The tick holding the lock may have read the runtime before the event a nudge is about.
            if (! $this->nudge || $this->attempt < self::NUDGE_RETRIES) {
                self::dispatch(
                    $this->app,
                    $this->sessionId,
                    $this->attempt + ($this->nudge ? 1 : 0),
                    $this->nudge
                )->delay(now()->addSeconds(self::BUSY_RETRY_SECONDS));
            }

            return;
        }

        try {
            // Another tick may have finished the session while this one waited for the lock.
            if ($session->refresh()->isLive()) {
                $this->tick($session);
            }
        } finally {
            $lock->release();
        }
    }

    private function tick(AgentTaskSession $session): void
    {
        if ($session->harnessStatus() === HarnessStatusEnum::AWAITING_EXTENSION) {
            if (! $this->nudge) {
                $this->awaitExtension($session);
            }

            return;
        }

        try {
            $tick = HarnessFactory::forSession($session)->poll($session);
        } catch (Throwable $e) {
            if (! $this->nudge && ! $session->endedElsewhere()) {
                $this->handleUnreachable($session, $e);
            }

            return;
        }

        if ($session->endedElsewhere()) {
            return;
        }

        // Before the tick is absorbed: that would close the session, and this job is not over.
        if (ContinueAfterModelLimitAction::appliesTo($session, $tick)) {
            $this->continueAfterLimit($session, $tick);

            return;
        }

        new AbsorbHarnessTickAction($session, $tick)->execute();
        RunningTurnStatus::remember($session, $tick);

        // After the tick, never before it: an unreachable machine returned above, so the extra SSH login
        // this needs is to a machine that just answered.
        if (DeliverSessionFilesAction::appliesTo($session)) {
            new DeliverSessionFilesAction($session)->execute();
        }

        if ($this->stopForSubstitutedModel($session, $tick)) {
            return;
        }

        // Regular ticks only: a nudge that reaches a limit would open a second polling chain through the
        // extension request. The next regular tick enforces it.
        if (! $this->nudge && $this->stopForCost($session, $tick)) {
            return;
        }

        if ($session->isChat() && in_array($tick->status, [HarnessStatusEnum::IDLE, HarnessStatusEnum::FAILED], true)) {
            new DeliverCodingChatTurnAction($session, $tick, attempt: $this->attempt)->execute();

            return;
        }

        if ($tick->status === HarnessStatusEnum::IDLE || $tick->status->isTerminal()) {
            if (new ReviewBeforePushAction($session, $tick)->execute()) {
                if (! $this->nudge) {
                    $this->pollAgain($session, $this->attempt + 1);
                }

                return;
            }

            new FinalizeHarnessSessionAction($session, $tick)->execute();

            return;
        }

        if ($tick->status->isWaitingOnAHuman()) {
            if ($this->nudge) {
                return;
            }

            if (ChaseWaitingRunAction::appliesTo($session) && new ChaseWaitingRunAction($session, $tick)->execute()) {
                return;
            }

            $this->pollAgain($session, $this->attempt);

            return;
        }

        if ($tick->status === HarnessStatusEnum::RUNNING) {
            $silence = new RecoverSilentHarnessRunAction($session, $tick)->execute();

            if ($silence !== null) {
                if ($session->isChat()) {
                    $this->stopChatTurn($session, 'silence limit');
                } elseif (! new DeliverUnreviewedWorkAction($session, $silence)->execute()) {
                    $this->fail($session, $silence, HarnessStatusEnum::FAILED);
                }

                return;
            }

            new PostCodingChatProgressAction($session, $tick)->execute();
        }

        if ($this->nudge) {
            return;
        }

        $maxMinutes = new SessionCostService()->maxActiveMinutesFor($session);

        if ($this->attempt >= $this->maxAttempts($session, $maxMinutes)) {
            $this->reachLimit($session, $tick, 'time limit of ' . $maxMinutes . ' minutes');

            return;
        }

        $this->pollAgain(
            $session,
            $this->attempt + 1,
            PostCodingChatProgressAction::secondsToNextMinute($session, $tick)
        );
    }

    /**
     * Time spent waiting for the plan to reset is not work, so it does not count toward the time limit.
     */
    private function continueAfterLimit(AgentTaskSession $session, HarnessTick $tick): void
    {
        try {
            $continued = new ContinueAfterModelLimitAction($session, $tick)->execute();
        } catch (SessionEndedException) {
            return;
        } catch (Throwable $e) {
            if (! $this->nudge) {
                $this->handleUnreachable($session->refresh(), $e);
            }

            return;
        }

        if (! $this->nudge) {
            $this->pollAgain($session, $this->attempt + ($continued ? 1 : 0));
        }
    }

    /**
     * The time limit counts ticks, so a session's ticks must all be one length: an attended job keeps its
     * short cadence for its whole life, and its limit is the same number of minutes in more ticks.
     */
    private function maxAttempts(AgentTaskSession $session, int $maxMinutes): int
    {
        return (int) ceil($maxMinutes * 60 / self::intervalFor($session));
    }

    private function pollAgain(AgentTaskSession $session, int $attempt, ?int $delaySeconds = null): void
    {
        self::dispatch($this->app, $this->sessionId, $attempt)
            ->delay(Carbon::now()->addSeconds($delaySeconds ?? self::intervalFor($session)));
    }

    public static function intervalFor(AgentTaskSession $session): int
    {
        return $session->isAttended() ? self::ATTENDED_POLL_INTERVAL_SECONDS : self::POLL_INTERVAL_SECONDS;
    }

    /**
     * A runtime that cannot resolve its configured provider does not fail — it quietly answers with a
     * hosted model of its own choosing, which means tenant code going somewhere nobody approved. The
     * pinned model is therefore checked on every tick, and a mismatch stops the run.
     */
    private function stopForSubstitutedModel(AgentTaskSession $session, HarnessTick $tick): bool
    {
        if ($session->model === null) {
            return false;
        }

        $substitute = $tick->substitutedModel([$session->model]);

        if ($substitute === null) {
            return false;
        }

        $this->fail(
            $session,
            'Stopped: the harness answered with "' . $substitute . '" instead of the pinned model "'
            . $session->model . '". Nothing was sent to the intended provider.',
            HarnessStatusEnum::FAILED
        );

        return true;
    }

    private function stopForCost(AgentTaskSession $session, HarnessTick $tick): bool
    {
        $cap = new SessionCostService()->capFor($session);

        if ($cap === null || (float) $session->estimated_cost < $cap) {
            return false;
        }

        $this->reachLimit($session, $tick, 'cost limit of ' . Number::currency($cap, 'USD'));

        return true;
    }

    /**
     * Pauses for a human when the tenant has a `coding_extension` policy, stops otherwise — with the
     * post-mortem either way, so whoever reads it can tell a wedged run from one that was nearly done.
     */
    private function reachLimit(AgentTaskSession $session, HarnessTick $tick, string $limit): void
    {
        if ($session->isChat()) {
            $this->stopChatTurn($session, $limit);

            return;
        }

        if (new DeliverUnreviewedWorkAction($session, 'the job reached its ' . $limit . '.')->execute()) {
            return;
        }

        $postMortem = new SessionPostMortemService()->describe($session, $tick, $limit);

        if (new RequestSessionExtensionAction($session, $limit, $postMortem)->execute() !== null) {
            $this->pollAgain($session, $this->attempt);

            return;
        }

        new LearnFromStoppedRunAction($session, $tick)->execute();

        // The answer can take a minute, and a job cancelled meanwhile is already closed and announced.
        if ($session->endedElsewhere()) {
            return;
        }

        $this->fail($session, $postMortem['text'], HarnessStatusEnum::CANCELLED);
    }

    /**
     * A person is in a coding chat, so a limit stops the turn rather than asking for an extension or
     * closing the conversation: the interrupt closes the turn with an `interrupted` idle, which the next
     * tick delivers like any other turn. Only a runtime that never closes it ends the chat.
     */
    private function stopChatTurn(AgentTaskSession $session, string $limit): void
    {
        $maxAttempts = $this->maxAttempts($session, new SessionCostService()->maxActiveMinutesFor($session));

        if ($this->attempt >= $maxAttempts + self::CHAT_STOP_GRACE_TICKS) {
            $this->fail($session, 'The turn hit its ' . $limit . ' and did not stop when asked.', HarnessStatusEnum::FAILED);

            return;
        }

        HarnessFactory::interrupt($session);
        $this->pollAgain($session, $this->attempt + 1);
    }

    /**
     * Keeps ticking while parked, without touching the runtime: the approval decides, and this is what
     * notices the decision. The heartbeat is touched so the silence sweeper does not reap a session
     * that is quiet because it was told to be.
     */
    private function awaitExtension(AgentTaskSession $session): void
    {
        /** @var ApprovalRequest|null $request */
        $request = ApprovalRequest::query()
            ->where('apps_id', $this->app->getId())
            ->where('approval_type', RequestSessionExtensionAction::APPROVAL_TYPE)
            ->where('entity_id', $session->task_id)
            ->latest('id')
            ->first();

        $verdict = $this->extensionVerdict($request);

        if ($verdict === null) {
            $session->touchHeartbeat();
            $session->saveOrFail();
            $this->pollAgain($session, $this->attempt);

            return;
        }

        [$outcome, $status] = $verdict;

        $this->fail(
            $session,
            trim((string) $session->error_message . "\n\n" . $outcome),
            $status,
            interrupt: false
        );
    }

    /**
     * Null while the decision is still coming; otherwise why the run ends and as what.
     *
     * @return array{0: string, 1: HarnessStatusEnum}|null
     */
    private function extensionVerdict(?ApprovalRequest $request): ?array
    {
        if ($request === null) {
            return ['The request for more time no longer exists.', HarnessStatusEnum::CANCELLED];
        }

        return match ($request->status) {
            ApprovalStatusEnum::PENDING => $request->created_at->gt(Carbon::now()->subMinutes(self::EXTENSION_WAIT_MINUTES))
                ? null
                : $this->withdraw($request),
            ApprovalStatusEnum::APPROVED => $request->resolved_at?->gt(Carbon::now()->subMinutes(self::RESUME_GRACE_MINUTES))
                ? null
                : ['More time was approved, but the session could not be resumed.', HarnessStatusEnum::FAILED],
            default => ['More time was not approved (' . $request->status->value . ').', HarnessStatusEnum::CANCELLED],
        };
    }

    /**
     * @return array{0: string, 1: HarnessStatusEnum}
     */
    private function withdraw(ApprovalRequest $request): array
    {
        $reason = 'Nobody approved more time within ' . self::EXTENSION_WAIT_MINUTES . ' minutes.';
        new CancelApprovalAction($request, $reason)->execute();

        return [$reason, HarnessStatusEnum::CANCELLED];
    }

    /**
     * Unreachable is not the same as finished. The container may be starting, or the machine may have
     * blipped, so a single failure re-queues; only sustained silence ends the run.
     */
    private function handleUnreachable(AgentTaskSession $session, Throwable $e): void
    {
        $session->error_message = $e->getMessage();
        $session->saveOrFail();

        if ($this->attempt >= $this->maxAttempts($session, new SessionCostService()->maxActiveMinutesFor($session))) {
            // The pull request quotes this reason, and the exception can name the machine's address.
            $delivery = new DeliverUnreviewedWorkAction($session, 'the machine stopped answering.', interrupt: false);

            if ($delivery->execute()) {
                return;
            }

            $this->fail(
                $session,
                'The coding session became unreachable: ' . $e->getMessage(),
                HarnessStatusEnum::FAILED,
                interrupt: false,
                silence: true,
            );

            return;
        }

        $this->pollAgain($session, $this->attempt + 1);
    }

    /**
     * Marking the row terminal does nothing to the container: without the interrupt the model keeps
     * working, and spending, on a session nobody is watching any more. Skipped only when the harness is
     * already unreachable, where the call could only fail and report.
     */
    private function fail(
        AgentTaskSession $session,
        string $reason,
        HarnessStatusEnum $status,
        bool $interrupt = true,
        bool $silence = false,
    ): void {
        if ($session->isChat()) {
            new CloseCodingChatAction(
                session: $session,
                reason: $reason,
                status: $status,
                interrupt: $interrupt,
            )->execute();

            return;
        }

        if ($interrupt) {
            HarnessFactory::interrupt($session);
        }

        $session->status = $status->value;
        $session->error_message = $reason;
        $session->saveOrFail();

        new FinalizeHarnessSessionAction($session, failureReason: $reason, silence: $silence)->execute();
    }
}
