<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Models;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Github\Client as GitHubClient;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\LaunchStageEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HandoffJson;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int|null $users_id
 * @property string|null $launch_stage
 * @property int|null $agent_id
 * @property int|null $plan_id
 * @property int $task_id
 * @property int|null $chat_session_id
 * @property int|null $attended_session_id
 * @property int|null $agent_machine_id
 * @property string|null $repo_slug
 * @property string $harness
 * @property string|null $external_session_id
 * @property string $status
 * @property string|null $container_name
 * @property int|null $port
 * @property string|null $endpoint
 * @property string|null $server_password
 * @property string|null $workspace_path
 * @property Carbon|null $workspace_reaped_at
 * @property string|null $session_data_path
 * @property string|null $branch
 * @property string|null $pull_request_url
 * @property int|null $continues_session_id
 * @property int|null $retry_of_session_id
 * @property string|null $last_cursor
 * @property int $turn_offset
 * @property int|null $last_message_at
 * @property string|null $provider
 * @property string|null $model
 * @property string|null $credential_source
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property string $estimated_cost
 * @property int $limit_extensions
 * @property string|null $handoff
 * @property string|null $error_message
 * @property int $agent_steer_count
 * @property bool $expects_changes
 * @property Carbon|null $started_at
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 */
class AgentTaskSession extends BaseModel
{
    use UuidTrait;
    /** The plan-input key marking a plan run (`DispatchHarnessTaskAction`). */
    public const string PLAN_ONLY = 'plan_only';

    /** The plan-input key marking a repository setup job (`set_up_coding_repository`). */
    public const string SETUP = 'setup';

    /** The plan-input key marking a job on a pull request no coding job opened. */
    public const string ADOPTED_PULL_REQUEST = 'adopted_pull_request';

    /** The plan-input key naming the branch the job starts from and its pull request merges into. */
    public const string BASE_BRANCH = 'base_branch';

    /** `credential_source` of a job that runs on a plan signed in on the machine, not on an API key. */
    public const string SUBSCRIPTION = 'subscription';

    /** The line a factory task run ends its final reply with; without it a stopped turn is not a finish. */
    public const string RUN_FINISHED_MARKER = 'TASK COMPLETE';

    protected $table = 'agent_task_sessions';
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'completed_at' => 'datetime',
            'workspace_reaped_at' => 'datetime',
            'is_deleted' => 'boolean',
            'expects_changes' => 'boolean',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id', 'id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id', 'id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(AgentMachine::class, 'agent_machine_id', 'id');
    }

    public function retryOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'retry_of_session_id', 'id');
    }

    public function isRetry(): bool
    {
        return $this->retry_of_session_id !== null;
    }

    public function chatSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'chat_session_id', 'id');
    }

    public function attendedSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'attended_session_id', 'id');
    }

    /**
     * A coding chat: a conversation drives this session turn by turn in the factory's own checkout. It
     * never finalizes on `idle` (the next message is the next turn), never pushes (the agent does, as
     * `akira` does), and has no `workspace_path`, so the reaper can never delete that checkout.
     */
    public function isChat(): bool
    {
        return $this->chat_session_id !== null;
    }

    /**
     * Someone else's pull request: the agent adds to it, and closing it stays theirs.
     */
    public function isOnAdoptedPullRequest(): bool
    {
        return (bool) (((array) $this->plan?->input)[self::ADOPTED_PULL_REQUEST] ?? false);
    }

    /**
     * Null for a job dispatched before this was recorded: it works from the repository's own.
     */
    public function baseBranch(): ?string
    {
        return ((array) $this->plan?->input)[self::BASE_BRANCH] ?? null;
    }

    public function usesSubscription(): bool
    {
        return $this->credential_source === self::SUBSCRIPTION;
    }

    /**
     * A job a person started from a conversation (`run_browser_job`): it reports to that conversation
     * and hears it while live, but finishes like any job — unlike a chat, which parks between turns.
     */
    public function isAttended(): bool
    {
        return $this->attended_session_id !== null;
    }

    /**
     * A factory run a workflow started for one of its tasks: a chat nobody types into. Its first turn
     * is the whole job, and its answer is that task's result, so it closes when the turn does.
     */
    public function isTaskRun(): bool
    {
        return $this->isChat() && $this->task?->parent_task_id !== null;
    }

    /**
     * The branch the task names, when its ticket's tasks share one (design, then logic). Otherwise one
     * branch per task, under the agent that works it and named for the task, so a person can tell from
     * the branch list who built what and find it on the board.
     */
    public function taskRunBranch(): ?string
    {
        $ticket = $this->isTaskRun() ? $this->task?->parent : null;

        if ($ticket === null) {
            return null;
        }

        $declared = TaskDirectives::branch($ticket->fullText());

        if ($declared !== null) {
            return $declared;
        }

        $owner = Str::slug((string) $this->agent?->name);
        $slug = TaskDirectives::branchSlug((string) $ticket->title);

        return ($owner !== '' ? $owner : 'agent') . '/task-' . $ticket->getId() . ($slug !== '' ? '-' . $slug : '');
    }

    public static function findInApp(int $id, Apps $app): ?self
    {
        /** @var self|null */
        return self::query()->where('id', $id)->fromApp($app)->first();
    }

    /**
     * The latest session whose job opened that pull request: a continuation reuses the branch and the
     * pull request, so the newest one holds the work a reviewer is looking at.
     */
    public static function forPullRequest(string $url, Apps $app, CompanyInterface $company): ?self
    {
        /** @var self|null */
        return self::query()
            ->where('pull_request_url', $url)
            ->fromApp($app)
            ->fromCompany($company)
            ->latest('id')
            ->first();
    }

    public static function liveChatFor(Agent $agent, Session $chat): ?self
    {
        /** @var self|null */
        return self::query()
            ->useWritePdo()
            ->where('agent_id', $agent->getId())
            ->where('chat_session_id', $chat->getId())
            ->notDeleted()
            ->live()
            ->latest('id')
            ->first();
    }

    public static function liveAttendedBy(Agent $agent, Session $conversation): ?self
    {
        /** @var self|null */
        return self::query()
            ->useWritePdo()
            ->where('agent_id', $agent->getId())
            ->where('attended_session_id', $conversation->getId())
            ->notDeleted()
            ->live()
            ->latest('id')
            ->first();
    }

    /**
     * False for a job dispatched to run, test, screenshot or inspect: an empty diff is then its
     * result, not the "answered in prose" failure the finalizer records otherwise.
     */
    public function expectsChanges(): bool
    {
        return ! $this->isPlanOnly() && (bool) ($this->expects_changes ?? true);
    }

    /**
     * Where the job runs, for an agent to repeat to a person instead of guessing.
     *
     * @return array{machine_id: int, machine: string, connected_through_kanvas_agent: bool, folder: string|null}|null
     */
    public function runsOn(): ?array
    {
        $machine = $this->machine;

        return $machine === null ? null : [
            'machine_id' => $machine->getId(),
            'machine' => $machine->name,
            'connected_through_kanvas_agent' => $machine->isRunner(),
            'folder' => $this->workspace_path,
        ];
    }

    /**
     * The handoff the run wrote at its end (`CodingPolicy::HANDOFF_REQUEST`), or null when it wrote none.
     *
     * @return array<string, mixed>|null
     */
    public function handoffData(): ?array
    {
        return HandoffJson::decode((string) $this->handoff);
    }

    /**
     * What the run said about the tests it ran. Said either way, so work whose suite is red never reads as a
     * clean finish.
     */
    public function testsReport(): ?string
    {
        $tests = $this->reportedTests();

        if ($tests === null) {
            return null;
        }

        $summary = Str::trimToNull((string) ($tests['summary'] ?? ''));
        $command = Str::trimToNull((string) ($tests['command'] ?? ''));
        $verdict = match ($tests['passed']) {
            true => '🧪 Tests passed',
            false => '❌ Tests failing',
            // A runner that is not installed, a suite that would not start: not a verdict on the change.
            default => '⚠️ Tests could not run',
        };

        return $verdict
            . ($summary !== null ? ': ' . $summary : '')
            . ($command !== null ? ' (`' . $command . '`)' : '');
    }

    /** Not a failing suite: the runner itself would not start on this machine. */
    public function testsCouldNotRun(): bool
    {
        $tests = $this->reportedTests();

        return $tests !== null && $tests['passed'] === null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reportedTests(): ?array
    {
        $tests = $this->handoffData()['tests'] ?? null;

        return is_array($tests) && array_key_exists('passed', $tests) ? $tests : null;
    }

    /**
     * A plan run reads the repository and answers with a plan for a person to approve; it never edits.
     * Read off the plan's input, which a retry reuses, so the retry is a plan run too.
     */
    public function isPlanOnly(): bool
    {
        return self::isPlanRun($this->plan);
    }

    public static function isPlanRun(?Plan $plan): bool
    {
        return (bool) (((array) ($plan?->input ?? []))[self::PLAN_ONLY] ?? false);
    }

    public function isSetup(): bool
    {
        return (bool) (((array) ($this->plan?->input ?? []))[self::SETUP] ?? false);
    }

    public function harnessName(): HarnessEnum
    {
        return HarnessEnum::from($this->harness);
    }

    public function harnessStatus(): HarnessStatusEnum
    {
        return HarnessStatusEnum::from($this->status);
    }

    public function isLive(): bool
    {
        return ! $this->harnessStatus()->isTerminal();
    }

    /**
     * Another process ended the job while this one was working on its own copy of the row. Saving that copy
     * would bring the job back to life.
     */
    public function endedElsewhere(): bool
    {
        $stored = self::query()->useWritePdo()->whereKey($this->getId())->value('status');

        return $stored !== $this->status && in_array($stored, HarnessStatusEnum::terminalValues(), true);
    }

    /**
     * Locked, so a cancel lands either before this and stops the turn, or after it and finds a turn to interrupt.
     *
     * @throws SessionEndedException
     */
    public function startTurn(string $externalSessionId): void
    {
        $this->getConnection()->transaction(function () use ($externalSessionId): void {
            self::query()->whereKey($this->getId())->lockForUpdate()->first();
            $this->assertNotEndedElsewhere();

            $this->external_session_id = $externalSessionId;
            $this->status = HarnessStatusEnum::RUNNING->value;
            $this->touchHeartbeat();
            $this->saveOrFail();
        });
    }

    /**
     * @throws SessionEndedException
     */
    public function assertNotEndedElsewhere(): void
    {
        if ($this->endedElsewhere()) {
            throw new SessionEndedException('Session ' . $this->getId() . ' was ended while it was starting.');
        }
    }

    /**
     * The launch job writes the endpoint last; a row without one never reached a machine.
     */
    public function isProvisioned(): bool
    {
        return Str::trimToNull($this->endpoint) !== null;
    }

    public function launchStage(): ?LaunchStageEnum
    {
        return $this->launch_stage === null ? null : LaunchStageEnum::tryFrom($this->launch_stage);
    }

    /**
     * Saved quietly: a stage change is progress, not an outcome, and nothing should fire on it.
     */
    public function markLaunchStage(?LaunchStageEnum $stage): void
    {
        $this->launch_stage = $stage?->value;
        $this->touchHeartbeat();
        $this->saveQuietly();
    }

    public function usage(): HarnessUsage
    {
        return new HarnessUsage(
            inputTokens: $this->input_tokens,
            outputTokens: $this->output_tokens,
            cacheReadTokens: $this->cache_read_tokens,
            cacheWriteTokens: $this->cache_write_tokens,
        );
    }

    public function elapsedSeconds(): int
    {
        $start = $this->started_at ?? $this->created_at;

        if ($start === null) {
            return 0;
        }

        return (int) $start->diffInSeconds($this->completed_at ?? Carbon::now(), absolute: true);
    }

    /**
     * Silence is the only failure signal a harness reliably gives — a wedged provider call produces no
     * error event and no message, so "nothing new for a while" is what the sweeper and the supervisor
     * both key on.
     */
    public function secondsSinceHeartbeat(): ?int
    {
        if ($this->heartbeat_at === null) {
            return null;
        }

        return (int) $this->heartbeat_at->diffInSeconds(Carbon::now(), absolute: true);
    }

    public function markRunning(): void
    {
        $this->status = HarnessStatusEnum::RUNNING->value;
        $this->touchHeartbeat();
        $this->saveOrFail();
    }

    public function touchHeartbeat(): void
    {
        $this->heartbeat_at = Carbon::now();
    }

    /**
     * How long the agent itself has said nothing. Not the heartbeat: that is Kanvas polling, and it stays
     * fresh while a hung step keeps the agent silent. `last_message_at` is the runtime's epoch milliseconds.
     */
    public function minutesSinceLastMessage(): ?int
    {
        return $this->last_message_at !== null ? self::minutesSince((int) $this->last_message_at) : null;
    }

    /** Whole minutes since an epoch-milliseconds stamp, the runtime's unit and the one the run keeps. */
    public static function minutesSince(int $epochMs): int
    {
        return max(0, intdiv(Carbon::now()->getTimestampMs() - $epochMs, 60_000));
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNotIn('status', HarnessStatusEnum::terminalValues());
    }

    /**
     * One harness's sessions on one machine — the predicate every sweep starts from.
     *
     * A machine can host more than one harness, and the reaper acts on the filesystem, so "whose is
     * this" has to be asked identically everywhere it is asked. Written out per query it was already
     * three copies in two clause orders.
     */
    public function scopeOnMachine(Builder $query, int $machineId, HarnessEnum $harness): Builder
    {
        return $query->where('agent_machine_id', $machineId)->where('harness', $harness->value);
    }

    /**
     * Sessions on a machine whose checkout can be deleted: ended, older than the retention window, and
     * not already reaped. Oldest first, because the caller batches — without an order the choice of
     * which expired rows make the batch is the database's, and one can sit unreaped indefinitely.
     *
     * "Ended" is a terminal STATUS, not `completed_at IS NOT NULL`. A run that failed or was killed
     * frequently never reaches the code that stamps that column, and those are precisely the sessions
     * that leave the largest directories behind.
     */
    public function scopeWorkspaceReapable(
        Builder $query,
        int $machineId,
        int $retentionHours,
        HarnessEnum $harness
    ): Builder {
        $cutoff = Carbon::now()->subHours($retentionHours);

        return $query->onMachine($machineId, $harness)
            ->whereIn('status', HarnessStatusEnum::terminalValues())
            ->whereNotNull('workspace_path')
            ->whereNull('workspace_reaped_at')
            ->where(
                fn (Builder $ended): Builder => $ended
                    ->where('completed_at', '<', $cutoff)
                    ->orWhere(
                        fn (Builder $unstamped): Builder => $unstamped
                            ->whereNull('completed_at')
                            ->where('updated_at', '<', $cutoff)
                    )
            )
            ->orderByRaw('COALESCE(completed_at, updated_at) ASC');
    }

    /**
     * The latest session an agent ran for a job, scoped to that agent's tenant.
     *
     * A job id reaches us from an LLM, so the tenant filter is the thing stopping one company's agent
     * reporting on — or cancelling — another's work. Ten tools needed this and each wrote it out; one
     * of them forgetting a clause is a cross-tenant read that nothing would catch.
     */
    public static function forAgentJob(Agent $agent, int $taskId): ?self
    {
        /** @var self|null $session */
        $session = self::query()
            ->forTask($taskId)
            ->fromApp($agent->app)
            ->fromCompany($agent->company)
            ->latest('id')
            ->first();

        return $session;
    }

    /**
     * The pull request number, from the URL the push recorded.
     *
     * On the model because three tools were each re-deriving it from the same stored string.
     */
    public function pullRequestNumber(): ?int
    {
        return GitHubClient::pullRequestNumber($this->pull_request_url);
    }

    public function scopeForTask(Builder $query, int $taskId): Builder
    {
        return $query->where('task_id', $taskId);
    }
}
