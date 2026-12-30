<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Models;

use Baka\Casts\Json;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\UuidTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Contracts\HandlesAgentMention;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Models\AgentSwarm;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Ledger\Enums\LedgerConfigurationEnum;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Kanvas\NervousSystem\Models\BaseModel;
use Kanvas\NervousSystem\Plan\Concerns\TruncatesTitle;
use Kanvas\NervousSystem\Plan\Enums\PlanBlockedNeedsEnum;
use Kanvas\NervousSystem\Plan\Enums\PlanChangeTypeEnum;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Events\PlanBroadcast;
use Kanvas\NervousSystem\Plan\Observers\PlanObserver;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\NervousSystem\Project\Services\ProjectMentionTriggerService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Override;
use Throwable;

/**
 * Persistent record of an agent's plan — what it's pursuing, broken into tasks,
 * with progress tracking and optional human approval gating.
 *
 * Absorbs the AgentTask concept from the AI Agent Architecture doc §10:
 * task_type → plan_type, requires_review → requires_human_approval, etc.
 *
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int|null $agent_id
 * @property int|null $created_by_agent_id
 * @property int|null $swarm_id
 * @property bool $is_swarm_mission
 * @property int|null $users_id
 * @property int|null $parent_plan_id
 * @property int|null $project_id
 * @property int|null $assigned_users_id
 * @property string|null $entity_namespace
 * @property int|null $entity_id
 * @property string $plan_type
 * @property string $title
 * @property string|null $description
 * @property string $status
 * @property string|null $board_column_key
 * @property array|null $capability_declined_agent_ids
 * @property int $priority
 * @property \Illuminate\Support\Carbon|null $deadline_at
 * @property int $completion_pct
 * @property array|null $input
 * @property array|null $output
 * @property string|null $confidence_score
 * @property int|null $origin_session_id
 * @property string|null $blocked_needs
 * @property bool $requires_human_approval
 * @property int|null $approved_by_user_id
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property string|null $review_outcome
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property string|null $error_message
 * @property string|null $impact_summary
 * @property string|null $status_pill
 * @property bool $is_deleted
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Project|null $project
 */
#[ObservedBy([PlanObserver::class])]
class Plan extends BaseModel implements HandlesAgentMention
{
    use CascadeSoftDeletes;
    use EmitsLedgerEventsForEntity;
    use HasLightHouseCache;
    use HasTagsTrait;
    use TruncatesTitle;
    use UuidTrait;

    protected $cascadeDeletes = ['tasks', 'children'];

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'NervousSystemPlan';
    }

    protected $table = 'nervous_system_plans';

    public $timestamps = true;

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'apps_id' => 'integer',
            'companies_id' => 'integer',
            'agent_id' => 'integer',
            'created_by_agent_id' => 'integer',
            'assigned_users_id' => 'integer',
            'swarm_id' => 'integer',
            'users_id' => 'integer',
            'parent_plan_id' => 'integer',
            'entity_id' => 'integer',
            'priority' => 'integer',
            'completion_pct' => 'integer',
            'approved_by_user_id' => 'integer',
            'input' => Json::class,
            'output' => Json::class,
            'capability_declined_agent_ids' => Json::class,
            'requires_human_approval' => 'boolean',
            'is_swarm_mission' => 'boolean',
            'is_deleted' => 'boolean',
            'deadline_at' => 'datetime',
            'approved_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'plan_id', 'id')->where('is_deleted', 0);
    }

    /**
     * Asked for in a person's chat and running now with another agent: what `PostStillWorkingUpdateJob`
     * reports on. An agent working its own step (a coding chat) answers in that chat itself. A step
     * "running" for hours has stopped, and the stalled-task sweep owns that, not a cheerful update.
     */
    public function scopeWorkingForAConversation(Builder $query): Builder
    {
        return $query->whereNotNull('origin_session_id')
            ->whereNotNull('created_by_agent_id')
            ->where('status', PlanStatusEnum::ACTIVE->value)
            ->notDeleted()
            ->whereHas(
                'tasks',
                fn (Builder $tasks): Builder => $tasks->workingNow()->whereRaw(
                    'COALESCE(nervous_system_tasks.agent_id, nervous_system_plans.agent_id)'
                    . ' != nervous_system_plans.created_by_agent_id'
                )
            );
    }

    /** `Task::hasALiveRun()` for every task of the plan at once; a run's task lives in its own plan. */
    public function hasALiveRun(): bool
    {
        $ids = $this->tasks()->pluck('id');
        $runIds = Task::query()->whereIn('parent_task_id', $ids)->notDeleted()->pluck('id');

        return AgentTaskSession::query()->whereIn('task_id', $ids->merge($runIds))->live()->exists();
    }

    /**
     * The plan's own steps, not the questions they delegated: a sub-task's ending belongs to the task
     * that asked it, so a question left blocked never keeps a finished plan from reporting.
     */
    public function steps(): HasMany
    {
        return $this->tasks()->whereNull('parent_task_id');
    }

    public function everyTaskFinished(): bool
    {
        return $this->steps()->exists()
            && ! $this->steps()->whereNotIn('status', TaskStatusEnum::completedStatusValues())->exists();
    }

    /** "3 of 8 steps done", for a person following along. */
    public function stepsDone(): string
    {
        return sprintf('%d of %d steps done', $this->steps()->finished()->count(), $this->steps()->count());
    }

    public function blockedSteps(): HasMany
    {
        return $this->steps()->where('status', TaskStatusEnum::BLOCKED->value);
    }

    /** Still open, and every step left on it is blocked or held behind one that is, so nothing moves until somebody acts. */
    public function isStuck(): bool
    {
        return in_array($this->status, [PlanStatusEnum::DRAFT->value, PlanStatusEnum::ACTIVE->value], true)
            && $this->blockedSteps()->exists()
            && $this->steps()->open()->get()->every(fn (Task $step): bool => $step->isHeldByEarlierSteps());
    }

    /**
     * Open with work left, and none of it started, waiting or running: its agent's turn ended without
     * moving it, and no status change will ever say so.
     */
    public function isIdle(): bool
    {
        if (! in_array($this->status, [PlanStatusEnum::DRAFT->value, PlanStatusEnum::ACTIVE->value], true)
            || $this->is_deleted
            || $this->needsApproval()
            || $this->everyTaskFinished()
            || $this->isStuck()
        ) {
            return false;
        }

        return ! $this->steps()->open()->where('status', '!=', TaskStatusEnum::PENDING->value)->exists()
            && ! $this->hasALiveRun();
    }

    /**
     * When the plan last moved forward: a step finished, or the person wrote in the chat it came from. The
     * limits on agents going back and forth count from here; sending work back is part of that loop, so it
     * does not count.
     */
    public function lastMovedForwardAt(): ?Carbon
    {
        $typed = $this->originSession !== null
            ? AgentConversationMessage::query()
                ->ofSession($this->originSession)
                ->typedByAPerson()
                ->max('created_at')
            : null;

        return collect([$this->steps()->finished()->max('completed_at'), $typed])
            ->filter()
            ->map(static fn (string $at): Carbon => Carbon::parse($at))
            ->max();
    }

    /** Where a daily limit on this plan counts from. */
    public function limitsCountFrom(): Carbon
    {
        return collect([now()->subDay(), $this->lastMovedForwardAt()])->filter()->max();
    }

    /**
     * Who should hear about this plan: the agent that asked for it, preferred over the project's
     * current PM. That is right for a plan whose project has since changed hands, and it is the only
     * answer that exists when the creator delegated outside a project.
     */
    public function agentAwaitingIt(): ?Agent
    {
        $creator = $this->createdByAgent ?? $this->project?->pmAgent;

        return $this->project !== null && $creator?->is_active ? $creator : null;
    }

    /**
     * A blocked or finished plan whose work was sent back to run again. Left blocked, it is invisible to
     * the still-working updates and to the every-task-finished wake, so it would finish with nobody told;
     * left done, the orchestrator reads it as finished and moves on.
     */
    public function resumeIfNothingBlocks(): void
    {
        $from = $this->status;

        if (! in_array($from, [PlanStatusEnum::BLOCKED->value, PlanStatusEnum::DONE->value], true)
            || $this->tasks()->where('status', TaskStatusEnum::BLOCKED->value)->exists()
        ) {
            return;
        }

        $this->status = PlanStatusEnum::ACTIVE->value;
        $this->blocked_needs = null;
        $this->completed_at = null;
        $this->save();

        $this->emitLedgerEvent('plan.resumed', payload: ['status_from' => $from]);
        $this->broadcastChange(
            changeType: PlanChangeTypeEnum::UPDATED,
            previousStatus: $from,
        );
    }

    /**
     * Handed over while an earlier step was open, and that step ended while the plan was not being worked on.
     *
     * @return Collection<int, Task>
     */
    public function heldTasksThatMayStart(): Collection
    {
        return $this->tasks()
            ->whereNotNull('queued_at')
            ->where('status', TaskStatusEnum::PENDING->value)
            ->get()
            ->reject(fn (Task $task): bool => $task->waitsOnEarlierTasks())
            ->values();
    }

    /**
     * A failed run the work has moved past: its own task was dropped, or the task that sent it closed.
     * Left failed, it stays in the board's Blocked column for good though nothing waits on it any more.
     * The failure itself stays readable on `error_message` and the session row.
     */
    public function retireFailedAttempt(): void
    {
        if ($this->status !== PlanStatusEnum::FAILED->value
            || $this->tasks()->whereNotIn('status', TaskStatusEnum::completedStatusValues())->exists()
        ) {
            return;
        }

        $this->status = PlanStatusEnum::CANCELLED->value;
        $this->save();

        $this->emitLedgerEvent('plan.retired', payload: ['status_from' => PlanStatusEnum::FAILED->value]);
        $this->broadcastChange(
            changeType: PlanChangeTypeEnum::UPDATED,
            previousStatus: PlanStatusEnum::FAILED->value,
        );
    }

    /**
     * The agent that asked for this plan was told its last task finished, so closing the plan afterwards
     * is not news to it.
     */
    public function rememberFinishWasReported(): void
    {
        Cache::put($this->finishReportedKey(), true, now()->addHour());
    }

    public function finishWasReported(): bool
    {
        return Cache::has($this->finishReportedKey());
    }

    /** The wake that carried the report was abandoned, so closing the plan is news to that agent again. */
    public function forgetFinishWasReported(): void
    {
        Cache::forget($this->finishReportedKey());
    }

    /**
     * That agent answers the person in their conversation in its own words, so the done alert does not
     * repeat it there. Set when its wake is sent, because the plan is often closed during that wake.
     */
    public function rememberAnswerIsComing(): void
    {
        Cache::put($this->answerComingKey(), true, now()->addHour());
    }

    public function answerIsComing(): bool
    {
        return Cache::has($this->answerComingKey());
    }

    /** The answer never reached the conversation, so the done alert has to say it after all. */
    public function forgetAnswerIsComing(): void
    {
        Cache::forget($this->answerComingKey());
    }

    private function finishReportedKey(): string
    {
        return 'ns:plan:' . $this->getId() . ':finish-reported';
    }

    private function answerComingKey(): string
    {
        return 'ns:plan:' . $this->getId() . ':answer-coming';
    }

    /**
     * A Plan is a valid agent-conversation entity (a worker is woken with the Plan in scope), and the
     * chat/context path calls getName() on the entity the way it does for a Lead/People. Expose the
     * title so a Plan-scoped run doesn't fatal on the missing method.
     */
    public function getName(): string
    {
        return $this->title ?? '';
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_plan_id', 'id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_plan_id', 'id')->where('is_deleted', 0);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id', 'id');
    }

    /**
     * The agent that asked for this work, as opposed to `agent()`, which is whoever is doing it now.
     *
     * Set once at creation and never reassigned — that is the whole point: it is who to report back
     * to when the plan lands, and delegation must not overwrite it.
     */
    public function createdByAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'created_by_agent_id', 'id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'assigned_users_id', 'id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id', 'id');
    }

    #[Override]
    public function handleAgentMention(Agent $agent, Message $mention, int $threadRootId): ?object
    {
        if ($this->is_deleted) {
            return null;
        }

        $project = $this->project;
        if ($project === null || $project->is_deleted || $project->agent_id !== $agent->getId()) {
            return null;
        }

        $focus = sprintf(
            'You were @mentioned on the thread of PLAN #%d "%s" (status: %s). The person is asking about '
            . 'THIS plan specifically — read this plan and its tasks in the Context and answer about it '
            . 'directly. Do NOT give a whole-project status unless they ask for one.',
            $this->getId(),
            $this->title,
            $this->status,
        );

        return new WakeAgentForProjectJob(
            $project,
            WakeAgentForProjectJob::REASON_MENTION,
            new ProjectMentionTriggerService()->buildTrigger($mention, $focus),
            $threadRootId,
            mentionMessageId: (int) $mention->getId(),
        );
    }

    /**
     * An agent-assigned plan's lifecycle events are the agent's work, so attribute them to the
     * Agent even though a human (users_id) may have created/owns it. Only fall back to the human
     * owner when there's no agent. Override of the trait default — no #[Override] (concrete method).
     */
    protected function resolveDefaultActorType(): string
    {
        if ($this->agent_id !== null) {
            return 'Agent';
        }
        if ($this->users_id !== null) {
            return 'User';
        }

        return 'System';
    }

    protected function resolveDefaultActorId(): ?int
    {
        return $this->agent_id ?? $this->users_id ?? null;
    }

    public function swarm(): BelongsTo
    {
        return $this->belongsTo(AgentSwarm::class, 'swarm_id', 'id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'approved_by_user_id', 'id');
    }

    /**
     * Status pill for the dashboard mission card. Honors an explicit
     * column value (allows agents/UI to set "LEARNING" for research-style
     * missions); falls back to a computed default from completion_pct
     * vs deadline progress when null.
     *
     * Default formula:
     *   - no deadline → ON_TRACK
     *   - past deadline & not done → BEHIND
     *   - completion_pct >= expected_pct + 25 → EXCEEDING_TARGET
     *   - completion_pct >= expected_pct + 10 → AHEAD_OF_TARGET
     *   - completion_pct >= expected_pct - 10 → ON_TRACK
     *   - else → BEHIND
     */
    public function getStatusPillAttribute(?string $value): ?string
    {
        if ($value !== null && $value !== '') {
            return $value;
        }

        if ($this->deadline_at === null) {
            return 'ON_TRACK';
        }

        $now = Carbon::now();

        if ($now->gt($this->deadline_at) && $this->status !== 'done') {
            return 'BEHIND';
        }

        $startedAt = $this->started_at ?? $this->created_at;
        if ($startedAt === null) {
            return 'ON_TRACK';
        }

        $totalSeconds = $this->deadline_at->diffInSeconds($startedAt, true);
        if ($totalSeconds <= 0) {
            return 'ON_TRACK';
        }

        $elapsedSeconds = max(0, $now->diffInSeconds($startedAt, true));
        $expectedPct = (int) min(100, ($elapsedSeconds / $totalSeconds) * 100);
        $delta = $this->completion_pct - $expectedPct;

        return match (true) {
            $delta >= 25 => 'EXCEEDING_TARGET',
            $delta >= 10 => 'AHEAD_OF_TARGET',
            $delta >= -10 => 'ON_TRACK',
            default => 'BEHIND',
        };
    }

    /**
     * Required because Social\Channels\Models\Channel stores `entity_id` as
     * varchar — Eloquent won't cast int → string for the FK pairing.
     */
    public function getStringIdAttribute(): string
    {
        return (string) $this->id;
    }

    /**
     * The human who asked for this plan, when one was recorded. Not `user`: an agent-owned run's user
     * is the agent's own account.
     */
    public function asker(): ?Users
    {
        if ($this->origin_users_id === null) {
            return null;
        }

        try {
            return Users::getById((int) $this->origin_users_id);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Asked on a channel or board other people also ask in: the session there belongs to whoever
     * opened it, so its stored user is not the person who asked for this plan.
     */
    public function askedInASharedConversation(): bool
    {
        $sessionUser = $this->originSession?->user;
        $sessionUserId = is_array($sessionUser) ? (int) ($sessionUser['id'] ?? 0) : 0;

        return $this->origin_users_id !== null && $sessionUserId !== (int) $this->origin_users_id;
    }

    /**
     * An agent created it from a person's conversation, so that person waits there for how it ends and
     * the agent answers them there, whoever runs the board it sits on.
     */
    public function isAwaitedInAConversation(): bool
    {
        return $this->origin_channel_id !== null && $this->created_by_agent_id !== null;
    }

    /**
     * Put on a board by an agent that does not run it: its outcome is that agent's to report, to the
     * person who asked, and nobody watching the board is that person.
     */
    public function wasHandedOffByItsCreator(): bool
    {
        $creator = $this->createdByAgent;

        return $creator !== null && (bool) $this->project?->isHandedOffBy($creator);
    }

    /** The conversation's channel, distinct from the activity channels owned by this plan. */
    public function originChannel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'origin_channel_id');
    }

    /**
     * The conversation it was asked for in — narrower than `originChannel`, and what actually renders.
     *
     * A chat thread is session-scoped: every turn carries the session uuid and the `ai-chat` type, so a
     * report posted to the channel without them sits outside the conversation and is never seen.
     */
    public function originSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'origin_session_id');
    }

    /**
     * Where the plan was asked for, so its outcome is reported back into that conversation instead of
     * only onto its own Activities channel, which nobody is subscribed to. `users_id` is the plan's
     * OWNER, another agent on agent-created work, so the human who was talking comes from the session.
     */
    public function rememberOrigin(?Session $session, ?Users $asker = null): void
    {
        $this->origin_channel_id = $session?->channel_id;
        $this->origin_session_id = $session?->getId();

        // A session is not always one person's: a channel or project mention runs on a shared one whose
        // stored user is whoever it was opened for. A caller that knows who asked says so.
        $sessionUser = $session?->user;
        $this->origin_users_id = $asker?->getId() ?? (is_array($sessionUser) && isset($sessionUser['id'])
            ? (int) $sessionUser['id']
            : null);

        $this->saveQuietly();
    }

    /**
     * Whether this plan is blocked on something only a person can resolve.
     */
    public function blockedNeedsAHuman(): bool
    {
        return PlanBlockedNeedsEnum::tryFrom((string) $this->blocked_needs)?->interruptsAPerson() ?? false;
    }

    public function socialChannels(): HasMany
    {
        return $this->hasMany(Channel::class, 'entity_id', 'string_id')
            ->whereIn(
                'entity_namespace',
                [
                    self::class,
                    SystemModules::getLegacyNamespace(self::class),
                ],
            )
            ->where('is_deleted', 0);
    }

    public function recentActivityMessages(int $limit = 15): Collection
    {
        $channel = $this->socialChannels()->first();

        return $channel === null
            ? new Collection()
            : $channel->messages()->orderByDesc('messages.id')->limit($limit)->get();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn(
            'status',
            array_map(fn ($s) => $s->value, PlanStatusEnum::openStatuses()),
        );
    }

    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->where('status', PlanStatusEnum::AWAITING_APPROVAL->value);
    }

    public function scopeForEntity(Builder $query, string $entityClass, int $entityId): Builder
    {
        return $query
            ->where('entity_namespace', $entityClass)
            ->where('entity_id', $entityId);
    }

    public function needsApproval(): bool
    {
        return $this->requires_human_approval && $this->approved_at === null;
    }

    /**
     * Takes a plan off the TODO column once its work actually begins. A plan still waiting on sign-off
     * goes to awaiting_approval instead — starting a task is what asks for the approval, never what
     * slips past it.
     */
    public function startWork(): void
    {
        if ($this->status !== PlanStatusEnum::DRAFT->value) {
            return;
        }

        $previousStatus = $this->status;
        $this->status = PlanStatusEnum::ACTIVE->heldForApproval($this->needsApproval())->value;

        if ($this->status === PlanStatusEnum::ACTIVE->value) {
            $this->started_at ??= Carbon::now();
        }

        $this->saveOrFail();
        $this->announceUpdate($previousStatus);
    }

    public function announceUpdate(string $previousStatus, bool $fromSync = false): void
    {
        $this->emitLedgerEvent('plan.updated', payload: [
            'status_from' => $previousStatus,
            'status_to' => $this->status,
            'completion_pct' => $this->completion_pct,
        ]);

        $this->broadcastChange(PlanChangeTypeEnum::UPDATED, previousStatus: $previousStatus, fromSync: $fromSync);
    }

    /**
     * Default is ON. Only an explicitly stored falsy value (false / 0 / "0" / "") turns it off, and with it
     * every wake a change on the board causes.
     */
    public function broadcastsChanges(): bool
    {
        $value = $this->app->get(LedgerConfigurationEnum::BROADCAST_PLAN_EVENTS->value);

        return $value === null || (bool) $value;
    }

    public function broadcastChange(
        PlanChangeTypeEnum $changeType,
        ?Task $task = null,
        ?string $previousStatus = null,
        bool $fromSync = false,
    ): void {
        try {
            if (! $this->broadcastsChanges()) {
                return;
            }

            PlanBroadcast::dispatch(
                $this,
                $changeType,
                $task,
                $previousStatus,
                $fromSync,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function recomputeCompletionPct(): int
    {
        $total = (int) $this->tasks()->where('is_deleted', 0)->count();

        if ($total === 0) {
            $this->completion_pct = 0;
            $this->saveOrFail();

            return 0;
        }

        $done = (int) $this->tasks()
            ->where('is_deleted', 0)
            ->finished()
            ->count();

        $pct = intdiv($done * 100, $total);

        $this->completion_pct = $pct;
        $this->saveOrFail();

        return $pct;
    }
}
