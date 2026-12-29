<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\CodingOutcome;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretRedactor;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Notifications\PlanProgressNotification;
use Kanvas\NervousSystem\Plan\Support\MentionHandle;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Throwable;

/**
 * A coding run waiting on a question or a permission is chased the way a teammate would chase it:
 * the agent that dispatched it is woken at once to answer what it can, the person is asked again,
 * then someone else, and finally the work is pushed and put down with a note.
 *
 * The clock counts only the company's open hours, so a question asked in the evening is chased the next
 * morning instead of being stopped overnight. Waiting never counts toward the run's own time limit (the
 * poller re-polls on the same attempt), which is why this, and nothing else, ends an unanswered run.
 */
final class ChaseWaitingRunAction
{
    use PostsSessionActivity;

    public const string STATE = 'waiting_chase';

    public const int DEFAULT_REMIND_MINUTES = 15;
    public const int DEFAULT_ESCALATE_MINUTES = 60;
    public const int DEFAULT_STOP_MINUTES = 240;

    private const int MAX_COUNTED_GAP_SECONDS = 600;

    private const int STEP_ASKED = 0;
    private const int STEP_REMINDED = 1;
    private const int STEP_ESCALATED = 2;

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly HarnessTick $tick,
    ) {
    }

    /**
     * A chat or an attended job has the person in the conversation already, answering turn by turn.
     */
    public static function appliesTo(AgentTaskSession $session): bool
    {
        return ! $session->isChat() && ! $session->isAttended();
    }

    /**
     * First sight of what a run is waiting on: start its clock and wake the plan's agent with what it may answer.
     *
     * @param list<HarnessQuestion|HarnessPermissionRequest> $asks
     * @param list<HarnessQuestion|HarnessPermissionRequest>|null $wake what the agent is woken for, all of it when null
     */
    public static function begin(AgentTaskSession $session, array $asks, ?array $wake = null): void
    {
        if ($asks === [] || ! self::appliesTo($session)) {
            return;
        }

        self::startClock($session, $asks[0]);

        /** @var Plan|null $plan */
        $plan = $session->plan;
        $wake ??= $asks;

        if ($plan === null || $wake === []) {
            return;
        }

        $kind = $wake[0] instanceof HarnessQuestion ? 'question' : 'permission';
        $list = implode("\n", array_map(
            static fn (HarnessQuestion|HarnessPermissionRequest $ask): string => sprintf(
                '%s `%s`: %s',
                $kind,
                $ask->id,
                $ask->describe()
            ),
            $wake
        ));

        WakeAgentForPlanJob::dispatch(
            $plan,
            WakeAgentForPlanJob::REASON_RUN_WAITING,
            SessionSecretRedactor::for($session)->redact(
                sprintf("Coding job %d is waiting on:\n\n%s", $session->task_id, $list)
            ),
        );
    }

    public static function end(AgentTaskSession $session): void
    {
        if ($session->get(self::STATE) !== null) {
            $session->del(self::STATE);
        }
    }

    /**
     * @return bool whether the run was stopped
     */
    public function execute(): bool
    {
        $ask = $this->openAsk();

        if ($ask === null) {
            return false;
        }

        $state = $this->session->get(self::STATE);

        // A second ask after the first was answered, or a run whose clock never started.
        if (! is_array($state) || ($state['ask_id'] ?? null) !== $ask->id) {
            self::startClock($this->session, $ask);

            return false;
        }

        $now = Carbon::now();
        $open = (int) $state['open_seconds'];

        // Polls come a minute apart. A longer gap (the night's last closed poll to the morning's first open
        // one, or a stalled queue) is not open time, so one gap counts for MAX_COUNTED_GAP_SECONDS at most.
        if ($this->hours()?->isOpenAt($now) ?? true) {
            $open += min(self::MAX_COUNTED_GAP_SECONDS, max(0, $now->getTimestamp() - (int) $state['counted_at']));
        }

        $state['open_seconds'] = $open;
        $state['counted_at'] = $now->getTimestamp();
        $step = (int) $state['step'];
        $minutes = intdiv($open, 60);

        if ($step >= self::STEP_ESCALATED && $minutes >= $this->stopMinutes()) {
            $this->stop($ask, $minutes);

            return true;
        }

        $escalateAt = $this->minutes(ConfigurationEnum::QUESTION_ESCALATE_MINUTES, self::DEFAULT_ESCALATE_MINUTES);
        $remindAt = $this->minutes(ConfigurationEnum::QUESTION_REMIND_MINUTES, self::DEFAULT_REMIND_MINUTES);

        if ($step === self::STEP_REMINDED && $minutes >= $escalateAt) {
            $this->escalate($ask, $minutes);
            $state['step'] = self::STEP_ESCALATED;
        } elseif ($step === self::STEP_ASKED && $minutes >= $remindAt) {
            $this->remind($ask, $minutes);
            $state['step'] = self::STEP_REMINDED;
        }

        $this->session->set(self::STATE, $state);

        return false;
    }

    private static function startClock(AgentTaskSession $session, HarnessQuestion|HarnessPermissionRequest $ask): void
    {
        $session->set(self::STATE, [
            'ask_id' => $ask->id,
            'open_seconds' => 0,
            'counted_at' => Carbon::now()->getTimestamp(),
            'step' => self::STEP_ASKED,
        ]);
    }

    private function openAsk(): HarnessQuestion|HarnessPermissionRequest|null
    {
        return $this->tick->questions[0] ?? $this->tick->permissions[0] ?? null;
    }

    private function remind(HarnessQuestion|HarnessPermissionRequest $ask, int $minutes): void
    {
        $permissions = $ask instanceof HarnessPermissionRequest ? $this->tick->permissions : [];

        $this->postBlockingAsk(
            $this->session,
            sprintf('⏰ Still waiting on you, %d min so far:', $minutes) . ($permissions !== []
                ? $this->permissionText($this->session, $permissions)
                : "\n\n" . $ask->describe()
                    . sprintf("\n\nJob %d. Reply here and the agent will pass it on.", $this->session->task_id)),
            'coding_question_reminder',
            'Coding job still waiting on you',
            $permissions !== [] ? $this->permissionCard($this->session, $permissions) : '',
        );
    }

    private function escalate(HarnessQuestion|HarnessPermissionRequest $ask, int $minutes): void
    {
        /** @var Plan|null $plan */
        $plan = $this->session->plan;

        if ($plan === null) {
            return;
        }

        $who = $this->escalationTargets($plan);
        $body = $this->redacted($this->session, sprintf(
            "⚠️ Nobody has answered this coding job for %d min. Can you decide?\n\n%s\n\n"
            . 'Job %d. Reply on this board and the agent will pass it on. Unanswered, the work is pushed to its '
            . 'branch and the job stops in %d more open minutes.',
            $minutes,
            $ask->describe(),
            $this->session->task_id,
            max(0, $this->stopMinutes() - $minutes),
        ));

        $mentions = $who
            ->map(fn (Users $user): ?string => MentionHandle::forUser($user, $plan->app))
            ->filter()
            ->map(fn (string $handle): string => '@' . $handle)
            ->implode(' ');

        $this->postToPlan($this->session, trim($mentions . ' ' . $body), 'coding_question_escalation');

        foreach ($who as $user) {
            try {
                $user->notify(new PlanProgressNotification(
                    $plan,
                    'A coding job needs a decision',
                    $body,
                    [
                        'plan_id' => $plan->getId(),
                        'plan_uuid' => $plan->uuid,
                        'status' => $plan->status,
                    ],
                    ['mail', 'push', 'database', 'slack'],
                ));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Put down like a person would: the work goes up to the job's own branch so nothing is lost, the run
     * ends as failed (its task blocked), and the result note says what it was waiting on. An answer
     * after this is a `continue_self_hosted_coding_job` on that branch.
     */
    private function stop(HarnessQuestion|HarnessPermissionRequest $ask, int $minutes): void
    {
        $kind = $ask instanceof HarnessQuestion ? 'question' : 'permission request';
        $unanswered = sprintf('nobody answered its %s for %d open minutes.', $kind, $minutes);

        if (new DeliverUnreviewedWorkAction($this->session, $unanswered)->execute()) {
            self::end($this->session);

            return;
        }

        HarnessFactory::interrupt($this->session);

        $saved = $this->saveTheWork($ask);
        $reason = $this->redacted($this->session, sprintf(
            'Nobody answered its %s for %d open minutes: %s %s Reply with the answer and the agent picks it up '
            . 'again on the same branch.',
            $kind,
            $minutes,
            $ask->describe(),
            $saved,
        ));

        self::end($this->session);
        $this->session->error_message = $reason;
        $this->session->saveOrFail();

        new FinalizeHarnessSessionAction($this->session, failureReason: $reason)->execute();
    }

    /**
     * Through the push-approval policy when the company has one, like a finished job's push.
     */
    private function saveTheWork(HarnessQuestion|HarnessPermissionRequest $ask): string
    {
        $diff = HarnessFactory::diffOrNull($this->session);

        if ($diff === null || $diff->isEmpty() || $this->session->branch === null) {
            return 'It had not changed any files yet.';
        }

        $workInProgress = $this->redacted($this->session, 'waiting on ' . $ask->describe());

        try {
            $approval = new RequestPushApprovalAction($this->session, $diff, $workInProgress)->execute();
        } catch (Throwable $e) {
            report($e);

            return 'Its unfinished work could not be put up for push approval and is still on the machine for '
                . '24 hours.';
        }

        if ($approval !== null) {
            return 'Its unfinished work waits for push approval to branch ' . $this->session->branch . '.';
        }

        $result = new PushSessionAction($this->session, workInProgress: $workInProgress)->execute();

        if (CodingOutcome::hadNothingToPush($result)) {
            return 'It had no uncommitted changes, so branch ' . $this->session->branch . ' was not updated.';
        }

        return $result['pushed']
            ? 'Its unfinished work was pushed to branch ' . $this->session->branch . '.'
            : 'Its unfinished work could not be pushed (' . ($result['error'] ?? 'unknown reason') . ') and is still '
                . 'on the machine for 24 hours.';
    }

    /**
     * The plan's owner when that is someone other than the person already asked and not an agent's own
     * login; otherwise the company's admins.
     *
     * @return Collection<int, Users>
     */
    private function escalationTargets(Plan $plan): Collection
    {
        $askerId = $this->asker($plan)?->getId();
        $agentUserIds = array_values(array_filter([
            $plan->agent?->user?->getId(),
            $plan->createdByAgent?->user?->getId(),
            $this->session->agent?->user?->getId(),
        ]));
        $owner = $plan->user;

        if ($owner !== null && $owner->getId() !== $askerId && ! in_array($owner->getId(), $agentUserIds, true)) {
            return collect([$owner]);
        }

        return $this->companyAdmins()
            ->reject(
                fn (Users $user): bool => $user->getId() === $askerId || in_array($user->getId(), $agentUserIds, true)
            )
            ->values();
    }

    /**
     * @return Collection<int, Users>
     */
    private function companyAdmins(): Collection
    {
        $admins = collect();

        foreach ([RolesEnums::ADMIN, RolesEnums::OWNER] as $role) {
            try {
                $admins = $admins->merge(UsersRepository::getActiveCompanyAppUsersByRole(
                    $this->session->company,
                    $this->session->app,
                    $role->value
                )->get());
            } catch (ModelNotFoundException) {
                continue;
            }
        }

        return $admins->unique(fn (Users $user): int => $user->getId())->values();
    }

    private function hours(): ?BusinessHours
    {
        $company = $this->session->company;

        if (! $company instanceof Companies) {
            return null;
        }

        $hours = new BusinessHours($company);

        return $hours->hasSchedule() ? $hours : null;
    }

    private function stopMinutes(): int
    {
        return $this->minutes(ConfigurationEnum::QUESTION_STOP_MINUTES, self::DEFAULT_STOP_MINUTES);
    }

    private function minutes(ConfigurationEnum $key, int $default): int
    {
        $value = (int) ($this->session->company?->get($key->value) ?? $this->session->app?->get($key->value) ?? 0);

        return $value > 0 ? $value : $default;
    }
}
