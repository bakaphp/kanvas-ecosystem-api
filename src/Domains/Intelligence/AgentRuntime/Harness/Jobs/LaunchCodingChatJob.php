<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\CloseCodingChatAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\PostCodingChatMessageAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RestartFactoryServerAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPrompt;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\LaunchStageEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CheckoutInUseException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\CheckoutHolderNotice;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\HeldChatMessages;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskRunBoard;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Enums\TaskProgressEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportTaskProgressJob;
use Throwable;

/**
 * Opens the factory checkout for a coding chat and sends the first instruction. The factory writes the
 * persona, rules and baseline into the checkout itself, so the prompt is the person's words alone.
 */
class LaunchCodingChatJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    private const int TURN_CHECK_SECONDS = 60;

    public int $tries = 1;

    public function __construct(
        public readonly Apps $app,
        public readonly int $sessionId,
        public readonly string $instruction,
        public readonly bool $retriedAfterRelease = false,
    ) {
        $this->onQueue('coding');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $session = AgentTaskSession::findInApp($this->sessionId, $this->app);

        if ($session === null || ! $session->isLive()) {
            return;
        }

        $agent = $session->agent;
        $machine = $session->machine;

        if ($agent === null || $machine === null || $session->repo_slug === null) {
            $this->tellCouldNotStart($session, 'the run lost its agent, machine or repository.');

            new CloseCodingChatAction(
                $session,
                'The chat lost its agent, machine or repository before it could start.',
                HarnessStatusEnum::FAILED
            )->execute();

            return;
        }

        if ($session->isTaskRun() && $this->waitsForItsTurn($session, $agent)) {
            return;
        }

        try {
            $factory = HarnessFactory::codingFactoryFor($session);
            $opened = $factory->open(
                repo: $session->repo_slug,
                owner: $session->uuid,
                name: $agent->name,
                persona: CodingChatSettingEnum::personaFor($agent),
                taskRun: $session->isTaskRun(),
                branch: $session->taskRunBranch(),
                agentFolder: $this->agentFolderFor($session, $agent),
            );

            // `open` runs the baseline, for minutes. A chat ended or switched meanwhile was closed under
            // this job; writing to the row it holds would bring it back live on a checkout already released.
            if (! $session->fresh()?->isLive()) {
                $factory->release($session->repo_slug, $session->uuid);

                return;
            }

            $session->port = $opened['port'];
            $session->server_password = $opened['password'];
            $session->endpoint = 'http://127.0.0.1:' . $opened['port'];
            $session->session_data_path = $opened['directory'];
            $session->branch = $opened['branch'];
            $session->provider = $opened['provider'];
            $session->model = $opened['model'];
            WatchCodingChatJob::dispatch($this->app, $session->getId());

            $instruction = trim($this->instruction);

            if ($instruction === '') {
                // Opened by `/repo <App>` alone: the opencode session is created by the first message. With
                // nothing held the row goes idle and that message starts it; with something held the row
                // stays starting, so a message arriving now is held too instead of starting a second session.
                $instruction = HeldChatMessages::handOver(
                    $session,
                    static function () use ($session): string {
                        $held = implode("\n\n", HeldChatMessages::take($session));

                        if ($held === '') {
                            $session->status = HarnessStatusEnum::IDLE->value;
                            $session->markLaunchStage(null);
                        }

                        return $held;
                    }
                );

                if ($instruction === '') {
                    new PostCodingChatMessageAction(
                        $session,
                        '📂 Ready in **' . $session->repo_slug . '** on branch `' . $session->branch . '`. What should I do?'
                    )->execute();

                    return;
                }
            }

            $session->markLaunchStage(LaunchStageEnum::PROMPTING);

            new PostCodingChatMessageAction(
                $session,
                '📂 Working in **' . $session->repo_slug . '** on branch `' . $session->branch . '`. '
                . 'I will post here when this turn is done.'
            )->execute();

            $harness = HarnessFactory::forSession($session);
            RestartFactoryServerAction::retrying(
                $session,
                static fn () => $harness->start($session, new HarnessPrompt(task: $instruction, policy: ''))
            );

            foreach (HeldChatMessages::handOver($session, static fn (): array => HeldChatMessages::take($session)) as $held) {
                $harness->steer($session, $held);
            }
        } catch (CheckoutInUseException $e) {
            if ($session->isTaskRun()) {
                $this->waitForTheCheckout($session, $e);

                return;
            }

            $this->refuseHeldCheckout($session, $e);

            return;
        } catch (Throwable $e) {
            // An unreachable or refusing Mac is said in the chat; anything else is a fault worth tracking.
            if (! $e instanceof HarnessTransportException) {
                report($e);
            }

            $this->tellCouldNotStart($session, $e->getMessage());

            new CloseCodingChatAction($session, 'Could not start: ' . $e->getMessage(), HarnessStatusEnum::FAILED)->execute();

            return;
        }

        $session->markLaunchStage(null);
        PollHarnessSessionJob::dispatch($this->app, $session->getId());

        if ($session->isTaskRun()) {
            TaskRunBoard::started($session);
        }

        $this->tellTheOrchestrator(
            $session,
            TaskProgressEnum::LAUNCHED,
            sprintf(
                'is running on the factory Mac: %s in %s, branch `%s`.',
                $agent->name,
                (string) $session->repo_slug,
                (string) $session->branch,
            ),
        );
    }

    /**
     * A run is said through the task it works, to the agent that handed that task over: the run itself
     * lives on a plan of its own that nobody is watching.
     */
    private function tellTheOrchestrator(AgentTaskSession $session, TaskProgressEnum $progress, string $what): void
    {
        $ticket = $session->isTaskRun() ? $session->task?->parent : null;

        if ($ticket === null) {
            return;
        }

        ReportTaskProgressJob::tell(
            $ticket,
            $progress,
            '"' . $ticket->title . '" ' . $what,
            $session,
        );
    }

    private function tellCouldNotStart(AgentTaskSession $session, string $reason): void
    {
        $this->tellTheOrchestrator(
            $session,
            TaskProgressEnum::LAUNCH_FAILED,
            'could not start on the factory Mac: ' . $reason,
        );
    }

    /**
     * @param Collection<int, AgentTaskSession> $running
     */
    private function waitingLine(AgentTaskSession $session, Collection $running): string
    {
        $since = $session->started_at ?? $session->created_at;
        $minutes = $since !== null ? max(0, intdiv(now()->getTimestamp() - $since->getTimestamp(), 60)) : 0;
        $holder = $running->first();
        $holding = $holder?->task?->parent?->title ?? $holder?->task?->title;

        return sprintf('is waiting for the factory Mac (%d min so far): ', $minutes)
            . ($holder !== null
                ? sprintf('%s is working "%s" there.', $holder->agent?->name ?? 'another agent', (string) $holding)
                : 'another run is ahead of it in line.');
    }

    /**
     * An agent works its task runs one at a time, like a person: the next waits its turn, by the priority of
     * the plan it works for, then the oldest. Different agents run side by side, each in a folder of its own,
     * and take turns on the Mac's devices through the factory. A run whose turn has not come stays queued, its
     * card in the board's to-do column, and asks again in a minute — waiting is never a failure.
     */
    private function waitsForItsTurn(AgentTaskSession $session, Agent $agent): bool
    {
        $others = AgentTaskSession::query()
            ->where('agent_machine_id', $session->agent_machine_id)
            ->where('agent_id', $session->agent_id)
            ->where('id', '!=', $session->getId())
            ->whereNotNull('chat_session_id')
            ->notDeleted()
            ->live()
            ->with('task.parent.plan', 'task.plan')
            ->get()
            ->filter(static fn (AgentTaskSession $other): bool => $other->isTaskRun());

        $running = $others->filter(static fn (AgentTaskSession $other): bool => $other->isProvisioned());
        $aheadInLine = $others->contains(
            static fn (AgentTaskSession $other): bool => ! $other->isProvisioned() && $other->goesBefore($session)
        );

        if ($running->count() < CodingChatSettingEnum::maxTaskRunsFor($agent) && ! $aheadInLine) {
            if ($session->launchStage() === LaunchStageEnum::WAITING_FOR_FACTORY) {
                $session->markLaunchStage(LaunchStageEnum::PREPARING_WORKTREE);
            }

            return false;
        }

        TaskRunBoard::queued($session);
        $session->markLaunchStage(LaunchStageEnum::WAITING_FOR_FACTORY);
        $this->tellTheOrchestrator(
            $session,
            TaskProgressEnum::WAITING_FOR_FACTORY,
            $this->waitingLine($session, $running),
        );
        self::dispatch($this->app, $this->sessionId, $this->instruction)
            ->delay(Carbon::now()->addSeconds(self::TURN_CHECK_SECONDS));

        return true;
    }

    /**
     * The app's own folder is its builder's, the one a person at the Mac watches; any other coding agent
     * working a task on the app gets a folder of its own beside it, so the two can work at once. A chat
     * stays in the app's folder.
     */
    private function agentFolderFor(AgentTaskSession $session, Agent $agent): ?string
    {
        $project = $session->task?->parent?->plan?->project ?? $session->task?->plan?->project;
        $builder = $project !== null ? FactoryProjectSettingEnum::builderFor($project) : null;

        if (! $session->isTaskRun() || $builder === null || $builder->getId() === $agent->getId()) {
            return null;
        }

        return Str::slug($agent->name) ?: 'agent-' . $agent->getId();
    }

    /**
     * A launch that dies outside its own catch would leave the session STARTING, and the chat answering
     * "still opening" to every message until the sweeper reaps it ten minutes later.
     */
    public function failed(Throwable $e): void
    {
        try {
            $this->overwriteAppService($this->app);

            $session = AgentTaskSession::findInApp($this->sessionId, $this->app);

            if ($session !== null && $session->isLive()) {
                $this->tellCouldNotStart($session, $e->getMessage());

                new CloseCodingChatAction($session, 'Could not start: ' . $e->getMessage(), HarnessStatusEnum::FAILED)->execute();
            }
        } catch (Throwable $closing) {
            report($closing);
        }
    }

    /**
     * A task run works in the one checkout a person or a chat uses, so a checkout someone holds is waited
     * for like the Mac itself, never a failure. A finished run of ours still holding it (its release never
     * reached the Mac) is released first: a release stashes what a run left uncommitted, so nothing is lost.
     */
    private function waitForTheCheckout(AgentTaskSession $session, CheckoutInUseException $e): void
    {
        /** @var AgentTaskSession|null $holder */
        $holder = AgentTaskSession::query()
            ->fromApp($this->app)
            ->where('uuid', $e->holder)
            ->whereKeyNot($session->getId())
            ->first();

        if (! $this->retriedAfterRelease && $holder !== null && ! $holder->isLive()) {
            try {
                HarnessFactory::codingFactoryFor($session)?->release((string) $session->repo_slug, $holder->uuid);
            } catch (Throwable) {
            }

            self::dispatch(
                $this->app,
                $this->sessionId,
                $this->instruction,
                retriedAfterRelease: true,
            );

            return;
        }

        TaskRunBoard::queued($session);
        $session->markLaunchStage(LaunchStageEnum::WAITING_FOR_FACTORY);
        $holderNotice = new CheckoutHolderNotice($session, $e->holder)->message();
        $this->tellTheOrchestrator(
            $session,
            TaskProgressEnum::WAITING_FOR_FACTORY,
            'is waiting for its checkout on the factory Mac. ' . $holderNotice,
        );
        self::dispatch($this->app, $this->sessionId, $this->instruction)
            ->delay(Carbon::now()->addSeconds(self::TURN_CHECK_SECONDS));
    }

    /**
     * Said in place of the generic "could not start": the notice already says what to do, and the generic
     * one's "start again with /repo" would only be refused the same way.
     */
    private function refuseHeldCheckout(AgentTaskSession $session, CheckoutInUseException $e): void
    {
        $notice = new CheckoutHolderNotice($session, $e->holder)->message();

        new CloseCodingChatAction(
            session: $session,
            reason: $notice,
            status: HarnessStatusEnum::FAILED,
            notify: false,
        )->execute();

        new PostCodingChatMessageAction($session, $notice)->execute();
    }
}
