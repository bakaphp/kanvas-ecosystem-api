<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\Github\Client as GitHubClient;
use Kanvas\Connectors\OpenCode\Actions\ProvisionCodingSessionAction;
use Kanvas\Connectors\OpenCode\Actions\PushSessionBranchAction;
use Kanvas\Connectors\OpenCode\Actions\StopCodingSessionRuntimeAction;
use Kanvas\Connectors\OpenCode\DataTransferObject\CodingRepository;
use Kanvas\Connectors\OpenCode\DataTransferObject\ExistingPullRequest;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Connectors\OpenCode\Services\CodingModelResolver;
use Kanvas\Connectors\OpenCode\Services\CodingPolicy;
use Kanvas\Connectors\OpenCode\Services\GitHubRepositoryService;
use Kanvas\Connectors\OpenCode\Services\RepoAllowListService;
use Kanvas\Connectors\OpenCode\Services\SessionAttachmentService;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPrompt;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CodingJobAlreadyRunningException;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\LaunchTaskSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\CodingTaskAttempt;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\CreateAgentRunPlanAction;
use Kanvas\NervousSystem\Plan\Actions\WaitOnDelegatedWorkAction;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Support\DelegationOrigin;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Turns a coding brief into a Plan + Task (the durable record) plus a session row (the runtime state),
 * provisions somewhere to run, opens the harness session and hands off to the poller.
 *
 * The Plan/Task shape deliberately matches the pi.dev and Claude dispatchers — a coding job looks the
 * same on the board whichever backend runs it.
 */
class DispatchHarnessTaskAction
{
    public const string PLAN_TYPE = 'coding_job';

    /**
     * Asked of the plan run in fixed sections, so a person reads every plan the same way and the build
     * gets a brief it can follow.
     */
    public const string PLAN_REQUEST = "\n\n---\nDo NOT change any file. Read the repository and answer with a "
        . "plan for this work, in these sections:\n"
        . "1. What changes: each file to add or change, and why.\n"
        . "2. Approach: how it will work, and what you considered and rejected.\n"
        . "3. Tests: which tests you will add or run, and what each proves.\n"
        . "4. Risks: what could break, and anything you are unsure of.\n"
        . "5. Open questions: decisions only the person can make, as questions.\n"
        . 'Your final message must be the plan itself, complete; it is shown to the person as written.';

    private const int DEFAULT_MAX_CONCURRENT = 2;

    public function __construct(
        private readonly Agent $agent,
        private readonly string $task,
        private readonly ?string $repoSlug = null,
        private readonly ?Users $requestedBy = null,
        private readonly HarnessEnum $harness = HarnessEnum::OPENCODE,
        private readonly ?Session $session = null,
        /**
         * The session this one continues. Its branch, repository and pull request carry over, so a
         * follow-up lands on the work already pushed instead of branching off the base again and
         * quietly reverting it.
         */
        private readonly ?AgentTaskSession $continues = null,
        /**
         * Extra repositories to read from for this job, on top of the agent's standing ones. Slugs
         * only — they are resolved against the allow-list where the clone URL lives.
         *
         * @var list<string>
         */
        private readonly array $referenceSlugs = [],
        /**
         * Filesystem ids of files handed to the session beside the repository — a design, a screenshot.
         *
         * @var list<int>
         */
        private readonly array $attachmentIds = [],
        /**
         * The empty run this one replaces. Its task is reused rather than recorded again: the plan,
         * the parent link and the attempt all stand, only the session is new.
         */
        private readonly ?AgentTaskSession $retryOf = null,
        /**
         * False for a job that is meant to change nothing — run the app, run the tests, take a
         * screenshot — so an empty diff completes instead of failing and retrying.
         */
        private readonly bool $expectsChanges = true,
        /**
         * The job reports to `$session`, the conversation it was asked in, and hears it while live
         * (`run_browser_job`). Off, it reports only through its plan, as coding jobs do.
         */
        private readonly bool $attended = false,
        /**
         * Read the repository and answer with a plan for a person to approve; edits are denied and
         * nothing is pushed (`AgentTaskSession::isPlanOnly()`).
         */
        private readonly bool $planOnly = false,
        /**
         * Get the repository running and write its recipe (`set_up_coding_repository`): the session gets
         * the wider setup shell (`AgentTaskSession::isSetup()`).
         */
        private readonly bool $setup = false,
        /** The plan's task this job is for, when it is started from a plan with several (`DelegationOrigin`). */
        private readonly ?int $forTaskId = null,
        /** One of the agent's own models, for this job only (`CodingModelResolver::selectableModels()`). */
        private readonly ?string $model = null,
        /** Work on this pull request's branch, whoever opened it, instead of starting one of its own. */
        private readonly ?ExistingPullRequest $pullRequest = null,
        /** Start from this branch and merge into it, instead of the repository's own base branch. */
        private readonly ?string $baseBranch = null,
    ) {
    }

    public function execute(): Task
    {
        // The session is the only record of what this was started from, and its outcome has to resume that.
        $origin = DelegationOrigin::fromSession($this->session)->forTask($this->agent, $this->forTaskId);

        try {
            $job = $this->dispatch($origin);
        } catch (Throwable $e) {
            CodingTaskAttempt::recordRefusal($this->agent, $origin->task, $e);

            throw $e;
        }

        if ($origin->task !== null) {
            $this->parkTask($origin->task, $job);
        }

        return $job;
    }

    /**
     * Left pending, the task reads as not started and is handed out again. Someone may have closed it, or the job
     * may have ended, while it was being dispatched: only the task is locked, since a job that ends locks its own
     * row and then this one. A failure is only reported: the job is already running, and an error here would tell
     * the agent it never started.
     */
    private function parkTask(Task $task, Task $job): void
    {
        try {
            DB::connection('intelligence')->transaction(function () use ($task, $job): void {
                $current = Task::query()->whereKey($task->getId())->open()->lockForUpdate()->first();

                if ($current === null || ! Task::query()->useWritePdo()->whereKey($job->getId())->open()->exists()) {
                    return;
                }

                new WaitOnDelegatedWorkAction(
                    task: $current,
                    titles: [$job->title],
                    worker: $this->agent,
                )->execute();
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function dispatch(DelegationOrigin $origin): Task
    {
        $brief = trim($this->task);

        if ($brief === '') {
            throw new ValidationException('A coding task needs a description');
        }

        $resolver = new CodingModelResolver($this->agent->app, $this->agent);

        if ($this->model !== null) {
            $resolver->assertSelectable($this->model);
        }

        $repository = $this->resolveRepository();
        $this->assertBaseBranchExists($repository);
        $this->assertCanPush($repository);
        $attachmentIds = $this->resolveAttachmentIds();
        $session = $this->claim(
            $brief,
            $attachmentIds,
            $origin,
            $resolver,
            $repository
        );
        /** @var Task $task */
        $task = $session->task;

        if ($this->launchesItsOwnContainer()) {
            // Provisioning here would mean a `git clone` inside the caller's turn.
            LaunchTaskSessionJob::dispatch(
                app: $this->agent->app,
                sessionId: $session->getId(),
                brief: $this->launchBrief($brief),
                repoSlug: $this->repoSlug(),
                persona: Str::trimToNull((string) $this->agent->get(AgentCustomFieldEnum::SYSTEM_PROMPT->value)),
                referenceSlugs: $this->referenceSlugs,
                attachmentIds: $attachmentIds,
            );

            return $task;
        }

        $this->startNow($session, $this->launchBrief($brief), $repository);

        PollHarnessSessionJob::dispatch($this->agent->app, $session->getId());

        return $task;
    }

    /**
     * Two turns can be on one task at once, since an assignment and a comment each wake its agent. The checks and
     * the row they look for are one step, or both turns pass them.
     *
     * @param list<int> $attachmentIds
     */
    private function claim(
        string $brief,
        array $attachmentIds,
        DelegationOrigin $origin,
        CodingModelResolver $resolver,
        ?CodingRepository $repository
    ): AgentTaskSession {
        $lock = Cache::lock('coding-dispatch:' . $this->agent->app->getId() . ':' . $this->agent->company->getId(), 60);

        return $lock->block(30, function () use (
            $brief,
            $attachmentIds,
            $origin,
            $resolver,
            $repository
        ): AgentTaskSession {
            $this->assertNotAlreadyRunning($origin, $repository);
            $this->assertCapacity();

            $task = $this->retryOf === null
                ? $this->recordAsTask(
                    $brief,
                    $attachmentIds,
                    $origin,
                    $repository
                )
                : $this->taskToRetry($this->retryOf);

            return $this->newSession($task, $resolver)->setRelation('task', $task);
        });
    }

    /**
     * The same task on the same repository, or the same branch, is the same work. A setup job shares its containers
     * and database with every job of this agent on that repository, so it runs alone.
     */
    private function assertNotAlreadyRunning(DelegationOrigin $origin, ?CodingRepository $repository): void
    {
        if ($repository === null) {
            return;
        }

        $isSetup = $this->setup || $this->retryOf?->isSetup();

        $running = $this->liveJobs()
            ->where('agent_id', $this->agent->getId())
            ->whereIn('repo_slug', $this->storedNames($repository))
            ->when(! $isSetup, fn (Builder $jobs): Builder => $jobs->where(
                fn (Builder $same): Builder => $same
                    ->whereHas(
                        'plan',
                        fn (Builder $plan): Builder => $plan->where('input->' . AgentTaskSession::SETUP, true)
                    )
                    ->when($origin->task, fn (Builder $q, Task $task): Builder => $q->orWhereHas(
                        'task',
                        fn (Builder $job): Builder => $job->where('parent_task_id', $task->getId())
                    ))
                    ->when(
                        $this->startingBranch(),
                        fn (Builder $q, string $branch): Builder => $q->orWhere('branch', $branch)
                    )
            ))
            ->first();

        if ($running !== null) {
            throw new CodingJobAlreadyRunningException((int) $running->task_id, $repository->slug);
        }
    }

    /**
     * A session keeps the repository as it was asked for: its short name on the allow-list, or `owner/name`.
     *
     * @return list<string>
     */
    private function storedNames(CodingRepository $repository): array
    {
        return array_values(array_unique(array_filter([
            $this->repoSlug(),
            $repository->slug,
            GitHubClient::tryNormalizeRepository($repository->slug),
            GitHubClient::tryNormalizeRepository($repository->cloneUrl),
        ])));
    }

    /**
     * On the writer: the other job may be from a moment ago. A coding chat is left out: it runs in the factory's
     * own checkout, which the factory's per-checkout lock already bounds.
     *
     * @return Builder<AgentTaskSession>
     */
    private function liveJobs(): Builder
    {
        return AgentTaskSession::query()
            ->useWritePdo()
            ->fromApp($this->agent->app)
            ->fromCompany($this->agent->company)
            ->notDeleted()
            ->live()
            ->whereNull('chat_session_id');
    }

    /**
     * A tenant cap counted on the session table rather than on `plan_type`, which is an unindexed free
     * string. Refuses rather than queueing silently: a coding job that starts an hour later, after the
     * repository moved on, is worse than one that never started.
     */
    private function assertCapacity(): void
    {
        $app = $this->agent->app;
        $company = $this->agent->company;

        $limit = (int) ($company->get(ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value)
            ?? $app->get(ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value)
            ?? self::DEFAULT_MAX_CONCURRENT);

        if ($limit <= 0) {
            return;
        }

        $live = $this->liveJobs()->count();

        if ($live >= $limit) {
            throw new ValidationException(
                'This company already has ' . $live . ' coding session(s) running (limit ' . $limit . ').'
            );
        }
    }

    /**
     * Checked before anything is recorded, so a wrong id fails the tool call the model can still correct
     * instead of a launch nobody is watching. The launch job reads the bytes; this only proves the files
     * exist in this tenant.
     *
     * @return list<int>
     */
    private function resolveAttachmentIds(): array
    {
        if ($this->attachmentIds === []) {
            return [];
        }

        // Attach mode points at a server whose disk Kanvas does not control, so there is nowhere to put them.
        if (! $this->launchesItsOwnContainer()) {
            throw new ValidationException(
                'Attachments need a launched coding workspace; this app attaches to a static endpoint.'
            );
        }

        $files = new SessionAttachmentService($this->agent->app, $this->agent->company)
            ->resolve($this->attachmentIds);

        return array_map(static fn (Filesystem $file): int => $file->getId(), $files);
    }

    /**
     * @param list<int> $attachmentIds
     */
    private function recordAsTask(
        string $brief,
        array $attachmentIds,
        DelegationOrigin $origin,
        ?CodingRepository $repository
    ): Task {
        return new CreateAgentRunPlanAction(
            agent: $this->agent,
            brief: $brief,
            planType: self::PLAN_TYPE,
            requestedBy: $this->requestedBy,
            input: array_filter([
                'repo_slug' => $this->repoSlug(),
                'harness' => $this->harness->value,
                'attachment_ids' => $attachmentIds,
                // Kept so a retry can hand the same references to its session.
                'reference_slugs' => $this->referenceSlugs,
                AgentTaskSession::PLAN_ONLY => $this->planOnly,
                AgentTaskSession::SETUP => $this->setup,
                AgentTaskSession::ADOPTED_PULL_REQUEST => $this->adoptsPullRequest(),
                AgentTaskSession::BASE_BRANCH => $this->startingBase($repository),
            ]),
            // Carries where this was asked for, so the outcome is reported back into that conversation
            // rather than only onto a plan board nobody is subscribed to.
            session: $this->session,
            parentTask: $origin->task,
            parentPlan: $origin->plan,
        )->execute();
    }

    private function taskToRetry(AgentTaskSession $retryOf): Task
    {
        /** @var Task|null $task */
        $task = $retryOf->task;

        if ($task === null) {
            throw new ValidationException('Session ' . $retryOf->getId() . ' has no task to retry.');
        }

        return $task;
    }

    /**
     * Null for new work, which gets a branch of its own at checkout. A retry keeps the first run's, or a
     * follow-up would be redone from the base branch.
     */
    private function startingBranch(): ?string
    {
        return $this->pullRequest?->branch ?? $this->continues?->branch ?? $this->retryOf?->branch;
    }

    private function startingBase(?CodingRepository $repository): ?string
    {
        return $this->pullRequest?->baseBranch
            ?? $this->continues?->baseBranch()
            ?? $this->baseBranch
            ?? $repository?->baseBranch;
    }

    private function adoptsPullRequest(): bool
    {
        $before = $this->pullRequest === null
            ? $this->continues
            : AgentTaskSession::forPullRequest($this->pullRequest->url, $this->agent->app, $this->agent->company);

        return $before?->isOnAdoptedPullRequest() ?? $this->pullRequest !== null;
    }

    private function launchBrief(string $brief): string
    {
        return $this->planOnly ? $brief . self::PLAN_REQUEST : $brief;
    }

    private function newSession(Task $task, CodingModelResolver $resolver): AgentTaskSession
    {
        $app = $this->agent->app;
        $company = $this->agent->company;

        $session = new AgentTaskSession();
        $session->apps_id = $app->getId();
        $session->companies_id = $company->getId();
        $session->users_id = ($this->requestedBy ?? $this->agent->user)?->getId();
        $session->agent_id = $this->agent->getId();
        $session->plan_id = $task->plan_id;
        $session->task_id = $task->getId();
        $session->harness = $this->harness->value;
        $session->repo_slug = $this->repoSlug();
        $session->status = HarnessStatusEnum::STARTING->value;
        $session->expects_changes = $this->expectsChanges && ! $this->planOnly;
        $session->attended_session_id = $this->attended ? $this->session?->getId() : null;
        $model = $resolver->startingModel($this->model ?? $this->retryOf?->model);
        $session->provider = $model?->provider;
        $session->model = $model?->id;

        if ($this->retryOf !== null) {
            $session->retry_of_session_id = $this->retryOf->getId();
            $session->attended_session_id = $this->retryOf->attended_session_id;

            // The same model unless the tenant named a fallback: an empty run is more often the prompt
            // or the runtime than the model, and a second session already costs a full run.
            if (! $resolver->usesSubscription()) {
                $session->model = $resolver->fallbackModel() ?? $this->retryOf->model ?? $session->model;
            }
        }

        $session->branch = $this->startingBranch();
        $session->pull_request_url = $this->pullRequest?->url
            ?? $this->continues?->pull_request_url
            ?? $this->retryOf?->pull_request_url;
        $session->continues_session_id = $this->continues?->getId();
        $session->credential_source = match (true) {
            $resolver->usesSubscription() => AgentTaskSession::SUBSCRIPTION,
            $company->get(ConfigurationEnum::PROVIDER_API_KEY->value) !== null => 'company_byok',
            default => 'kanvas_managed',
        };
        // Stamped here, not in the provisioner: a row that dies before provisioning would otherwise
        // carry NULL timestamps, and the sweeper's `heartbeat_at < ?` can never match a NULL — so it
        // would hold one of the tenant's concurrency slots for good.
        $session->started_at = Carbon::now();
        $session->touchHeartbeat();
        $session->saveOrFail();

        return $session;
    }

    /**
     * Attach mode creates nothing, so there is nothing to wait for and the caller gets a live session
     * back immediately. A machine-backed launch clones a repository first, which does not belong in a
     * tool call.
     */
    private function launchesItsOwnContainer(): bool
    {
        return Str::trimToNull((string) $this->agent->app->get(ConfigurationEnum::STATIC_ENDPOINT->value)) === null;
    }

    private function startNow(AgentTaskSession $session, string $brief, ?CodingRepository $repository): void
    {
        try {
            new ProvisionCodingSessionAction(
                $session,
                $this->agent->app,
                $this->agent->company,
                $repository
            )
                ->execute();
            HarnessFactory::forSession($session)->start($session, $this->buildPrompt($brief, $repository));
        } catch (SessionEndedException) {
            return;
        } catch (Throwable $e) {
            $session->status = HarnessStatusEnum::FAILED->value;
            $session->error_message = $e->getMessage();
            $session->saveOrFail();

            // A launch that got as far as starting the runtime and then failed leaves one nothing else
            // will ever look for: this path never reaches the finalizer.
            new StopCodingSessionRuntimeAction($session)->execute();

            throw $e;
        }
    }

    /**
     * The LLM only ever names a slug; the URL comes from the agent's own allow-list. A free-typed clone
     * URL would let a prompt-injected agent aim a checkout — and later a push — at any repository.
     */
    private function resolveRepository(): ?CodingRepository
    {
        $slug = $this->repoSlug();

        if ($slug === null) {
            return null;
        }

        return new RepoAllowListService($this->agent)->resolveOrFail($slug);
    }

    private function assertBaseBranchExists(?CodingRepository $repository): void
    {
        if ($this->baseBranch === null || $this->pullRequest !== null || $repository === null) {
            return;
        }

        // Where GitHub cannot be asked, the checkout is what finds out.
        if ($this->gitHub($repository)?->hasBranch($this->baseBranch) === false) {
            throw new ValidationException(
                'The branch "' . $this->baseBranch . '" could not be found in ' . $repository->slug . '.'
            );
        }
    }

    /**
     * Before the work, not after it: a job whose push is going to be refused spends its whole run first.
     */
    private function assertCanPush(?CodingRepository $repository): void
    {
        $willPush = $this->expectsChanges && ! $this->planOnly && $this->retryOf === null;

        if (! $willPush || $repository === null) {
            return;
        }

        if ($this->pullRequest?->isProtected) {
            throw new ValidationException(
                'The branch of that pull request, "' . $this->pullRequest->branch . '", is protected on GitHub, so '
                . 'nothing can be pushed to it.'
            );
        }

        if ($this->pullRequest !== null) {
            PushSessionBranchAction::assertPushableBranch(
                $this->pullRequest->branch,
                $repository->baseBranch,
                $this->agent
            );
        }

        if ($this->gitHub($repository)?->isReadOnly()) {
            throw new ValidationException(
                'The agent\'s git token can read ' . $repository->slug . ' but not push to it, so the work could not '
                . 'be delivered. An admin gives that account write access, or sets another CODING_GIT_TOKEN.'
            );
        }
    }

    /**
     * Null when GitHub cannot be asked: no token, or a repository on another host.
     */
    private function gitHub(CodingRepository $repository): ?GitHubRepositoryService
    {
        $token = Str::trimToNull((string) $this->agent->get(AgentCustomFieldEnum::GIT_TOKEN->value));

        return $token === null || GitHubClient::tryNormalizeRepository($repository->cloneUrl) === null
            ? null
            : new GitHubRepositoryService($token, $repository->cloneUrl);
    }

    /**
     * A follow-up is about the same repository as the work it continues, so nobody should have to name
     * it twice — and naming a different one would put the new commits on a branch that belongs to
     * another repository's pull request.
     */
    private function repoSlug(): ?string
    {
        $slug = Str::trimToNull($this->repoSlug ?? $this->continues?->repo_slug);

        if ($slug === null) {
            return null;
        }

        // Canonical `owner/name`, because this string is the key the repository's memories are filed
        // under. People pass a URL one time and `owner/name` the next — both correct, both accepted —
        // and storing them verbatim filed one repository's lessons into two buckets that could not see
        // each other. A bare project name is not a GitHub reference and is kept as typed.
        return GitHubClient::tryNormalizeRepository($slug) ?? $slug;
    }

    /**
     * In launch mode the identity and the prior handoffs are written into the workspace as files, which
     * survive compaction. Attach mode has no workspace Kanvas controls, so the same content rides in the
     * prompt instead — one builder, two delivery routes, rather than two versions of the memory.
     */
    private function buildPrompt(string $brief, ?CodingRepository $repository = null): HarnessPrompt
    {
        $context = $this->launchesItsOwnContainer()
            ? null
            : new SessionContextBuilder($this->agent, $repository)->contextDocument();

        return new HarnessPrompt(
            task: 'TASK:' . "\n" . $brief,
            policy: CodingPolicy::BLOCK,
            repoRules: $repository?->rules,
            persona: Str::trimToNull((string) $this->agent->get(AgentCustomFieldEnum::SYSTEM_PROMPT->value)),
            memories: $context,
        );
    }
}
