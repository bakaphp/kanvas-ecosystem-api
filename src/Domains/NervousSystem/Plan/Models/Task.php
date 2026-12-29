<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Approvals\Traits\HasApprovals;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Kanvas\NervousSystem\Models\BaseModel;
use Kanvas\NervousSystem\Plan\Concerns\TruncatesTitle;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Observers\TaskObserver;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForTaskJob;
use Kanvas\Users\Models\Users;
use Override;

/**
 * One task inside a Plan. State transitions emit ledger events.
 *
 * @property int $id
 * @property string $uuid
 * @property int $plan_id
 * @property int|null $parent_task_id
 * @property int|null $agent_id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $sequence
 * @property string $title
 * @property string|null $description
 * @property string $status
 * @property array|null $result
 * @property string|null $blocked_reason
 * @property Carbon|null $wake_at
 * @property Carbon|null $queued_at
 * @property int|null $waiting_on_users_id
 * @property int|null $waiting_on_channel_id
 * @property string|null $current_attempt_id
 * @property int $revision
 * @property int|null $parent_revision
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property bool $is_deleted
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
#[ObservedBy([TaskObserver::class])]
class Task extends BaseModel
{
    use HasApprovals;
    use EmitsLedgerEventsForEntity;
    use TruncatesTitle;
    use UuidTrait;

    protected $table = 'nervous_system_tasks';

    public $timestamps = true;

    protected $guarded = [];

    protected $attributes = [
        'is_deleted' => 0,
        'revision' => 1,
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'parent_task_id' => 'integer',
            'agent_id' => 'integer',
            'revision' => 'integer',
            'parent_revision' => 'integer',
            'waiting_on_users_id' => 'integer',
            'waiting_on_channel_id' => 'integer',
            'apps_id' => 'integer',
            'companies_id' => 'integer',
            'sequence' => 'integer',
            'result' => Json::class,
            'is_deleted' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'wake_at' => 'datetime',
            'queued_at' => 'datetime',
        ];
    }

    /**
     * Explicit gating only. A task is saved on every status change of every plan in the platform, and a
     * policy lookup on each of those is a cost with no reader — the only approval a task raises is the
     * one the coding harness asks for before a push.
     *
     * No #[Override]: this overrides a CONCRETE trait method, which PHP does not treat as a valid
     * override target — the attribute fatals at class load.
     */
    protected static function approvalUsesLifecycleTriggers(): bool
    {
        return false;
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    /**
     * A Task is an agent-conversation entity (an assignee is woken with the Task in scope), and the
     * chat/context path calls getName() on the entity as it does for a Lead/People. Expose the title.
     */
    public function getName(): string
    {
        return $this->title ?? '';
    }

    /** Title and description together: where an orchestrator writes the `Repo:` / `Branch:` lines. */
    public function fullText(): string
    {
        return trim($this->title . "\n" . $this->description);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id', 'id');
    }

    /** Assigns it and wakes the agent; the wake holds a task whose earlier steps are not done yet. */
    public function handTo(Agent $agent): void
    {
        $this->agent_id = $agent->getId();
        $this->saveQuietly();

        WakeAgentForTaskJob::dispatch($this);
    }

    /** The task that delegated this one and is resumed by its outcome. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_task_id', 'id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_task_id', 'id')->where('is_deleted', 0);
    }

    public function childOutcomes(): HasMany
    {
        return $this->hasMany(TaskChildOutcome::class, 'parent_task_id', 'id');
    }

    /** The person who owes the answer this task is parked on. */
    public function waitingOn(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'waiting_on_users_id', 'id');
    }

    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('status', TaskStatusEnum::WAITING->value)->where('is_deleted', 0);
    }

    /**
     * Waiting tasks parked on this person, or asked in this channel. With an agent, only its own: another
     * agent's task counts just where it was asked in this very channel.
     */
    public function scopeWaitingOnPerson(
        Builder $query,
        Users $person,
        ?int $channelId = null,
        ?Agent $agent = null
    ): Builder {
        return $query
            ->waiting()
            ->where(
                fn (Builder $q): Builder => $q
                    ->where(
                        fn (Builder $theirs): Builder => $theirs
                            ->where('waiting_on_users_id', $person->getId())
                            ->when($agent !== null, fn (Builder $own): Builder => $own->ofAgent($agent))
                    )
                    ->when($channelId !== null, fn (Builder $c): Builder => $c->orWhere('waiting_on_channel_id', $channelId)),
            );
    }

    public function hasOpenChildren(): bool
    {
        return $this->children()->open()->exists();
    }

    /**
     * An earlier top-level task of the plan (lower sequence) has not finished well. Tasks sharing a
     * sequence run side by side; a sub-task belongs to its parent's turn and is never in line. A blocked
     * earlier task keeps this one waiting: logic is never built on a design that did not land.
     */
    public function waitsOnEarlierTasks(): bool
    {
        if ($this->parent_task_id !== null) {
            return false;
        }

        return $this->earlierUnfinishedSteps()->exists();
    }

    /**
     * @return Builder<self>
     */
    private function earlierUnfinishedSteps(): Builder
    {
        return self::query()
            ->where('plan_id', $this->plan_id)
            ->whereNull('parent_task_id')
            ->where('sequence', '<', (int) $this->sequence)
            ->whereNotIn('status', TaskStatusEnum::completedStatusValues())
            ->notDeleted();
    }

    /**
     * A coding run is still working this task, or a step it was handed to. Its outcome closes them, so
     * nothing else may.
     */
    public function hasALiveRun(): bool
    {
        $ids = [$this->getId(), ...$this->children()->pluck('id')->all()];

        return AgentTaskSession::query()->whereIn('task_id', $ids)->live()->exists();
    }

    /** Not started, and cannot be until an earlier step finishes, whether or not it was handed to anyone yet. */
    public function isHeldByEarlierSteps(): bool
    {
        return $this->status === TaskStatusEnum::PENDING->value
            && $this->waitsOnEarlierTasks();
    }

    /** Its agent works it on a factory machine, not in Kanvas. */
    public function runsInFactory(): bool
    {
        return $this->agent !== null && CodingChatSettingEnum::runsTaskInFactory($this->agent, $this->fullText());
    }

    /** Sent back, it starts with its own agent: the plan's agent ignores a wake about factory work. */
    public function rerunsInFactory(): bool
    {
        $owner = $this->plan?->agent;

        return $this->agent !== null
            && ($this->runsInFactory() || ($owner !== null && CodingChatSettingEnum::isEnabledFor($owner)));
    }

    /** Who is woken when this task goes from finished or blocked back to pending; null when nobody is. */
    public function agentWokenByAReset(): ?Agent
    {
        $plan = $this->plan;

        if ($plan === null || ! $plan->broadcastsChanges()) {
            return null;
        }

        // `WakeAgentForTaskJob` does nothing without a project.
        if ($this->rerunsInFactory()) {
            return $plan->project_id !== null && $this->agent->is_active ? $this->agent : null;
        }

        $owner = $plan->agent;

        return $owner?->is_active && ! CodingChatSettingEnum::isEnabledFor($owner) ? $owner : null;
    }

    /**
     * The next step's tasks that were handed to their agents too early and may start now that this one is
     * done. Factory work starts even if it was never held.
     *
     * @return Collection<int, self>
     */
    public function heldTasksThatMayStart(): Collection
    {
        if ($this->parent_task_id !== null) {
            return new Collection();
        }

        return self::query()
            ->where('plan_id', $this->plan_id)
            ->whereNull('parent_task_id')
            ->where('sequence', '>', (int) $this->sequence)
            ->where('status', TaskStatusEnum::PENDING->value)
            ->whereNotNull('agent_id')
            ->notDeleted()
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->filter(fn (self $next): bool => ! $next->waitsOnEarlierTasks()
                && ($next->queued_at !== null || $this->runsInFactory() || $next->runsInFactory()))
            ->values();
    }

    /** One caller wins, so two earlier steps ending together start this one once. */
    public function claimQueued(): bool
    {
        return self::query()->whereKey($this->getKey())->whereNotNull('queued_at')->update(['queued_at' => null]) === 1;
    }

    /** Not yet at a terminal status — pending, in progress or waiting. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', TaskStatusEnum::terminalStatusValues());
    }

    public function scopeFinished(Builder $query): Builder
    {
        return $query->whereIn('status', TaskStatusEnum::completedStatusValues());
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, TaskStatusEnum::terminalStatusValues(), true);
    }

    /** An answer resumes whoever holds the task, so one nobody holds would be delivered to no one. */
    public function holdIfUnheld(Agent $agent): void
    {
        if ($this->agent_id !== null) {
            return;
        }

        $this->agent_id = $agent->getId();
        $this->saveQuietly();
    }

    /**
     * The agent does the work, so an agent-assigned task's lifecycle events are attributed to the
     * Agent (own agent_id, else the parent plan's) even though a human may have created the plan.
     * Only when there's no agent at all do we fall back to the plan's human owner. Override of the
     * trait default — no #[Override] (the trait method is concrete; PHP would fatal).
     */
    protected function resolveDefaultActorType(): string
    {
        if ($this->agent_id !== null || $this->plan?->agent_id !== null) {
            return 'Agent';
        }
        if ($this->plan?->users_id !== null) {
            return 'User';
        }

        return 'System';
    }

    protected function resolveDefaultActorId(): ?int
    {
        return $this->agent_id ?? $this->plan?->agent_id ?? $this->plan?->users_id ?? null;
    }

    /**
     * What the worker reported when it finished this task, or null if nothing was recorded.
     */
    public function workerSummary(): ?string
    {
        $result = is_array($this->result) ? $this->result : [];
        $summary = trim((string) ($result['worker_summary'] ?? $result['note'] ?? ''));

        return $summary !== '' ? $summary : null;
    }

    /**
     * The summary trimmed to fit, keeping BOTH ends.
     *
     * These reports narrate first and answer last as often as not — one lead audit wrote four sentences
     * of method before "a total matching count of 33". Cutting the head off at a fixed length keeps the
     * preamble and throws away the number, which is the one part anyone asks about afterwards.
     */
    public function workerSummaryExcerpt(int $cap): ?string
    {
        $summary = $this->workerSummary();

        if ($summary === null || mb_strlen($summary) <= $cap) {
            return $summary;
        }

        return mb_substr($summary, 0, (int) round($cap * 0.6))
            . ' […] '
            . mb_substr($summary, -(int) round($cap * 0.4));
    }

    /**
     * Waiting tasks nothing is going to end: the wake is overdue, or there never was one — and no
     * delegated child is still running, because a parent waiting on live work is waiting as planned.
     */
    public function scopeOverdueWake(Builder $query): Builder
    {
        return $query
            ->waiting()
            ->where(fn (Builder $q): Builder => $q->whereNull('wake_at')->orWhere('wake_at', '<=', now()))
            ->whereDoesntHave('children', fn (Builder $q): Builder => $q->open());
    }

    /** The opposite of overdue: a wait something is still going to end. */
    public function scopeWaitingAsPlanned(Builder $query): Builder
    {
        return $query
            ->waiting()
            ->where(
                fn (Builder $q): Builder => $q
                    ->where('wake_at', '>', now())
                    ->orWhereHas('children', fn (Builder $child): Builder => $child->open()),
            );
    }

    /**
     * In progress, and started within the last three hours: past that it has stopped, and the stalled
     * sweep owns it. A factory run is created in progress and never stamps started_at.
     */
    public function scopeRunningRecently(Builder $query): Builder
    {
        return $query->where('status', TaskStatusEnum::IN_PROGRESS->value)
            ->whereRaw('COALESCE(started_at, created_at) >= ?', [now()->subHours(3)]);
    }

    /**
     * Running, or waiting on what is: a factory run (it lives on a plan of its own), or an MCP call that is
     * still going or waits for approval.
     */
    public function scopeWorkingNow(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $working): Builder => $working->runningRecently()
                ->orWhere(
                    fn (Builder $waiting): Builder => $waiting
                        ->where('status', TaskStatusEnum::WAITING->value)
                        ->where(
                            fn (Builder $source): Builder => $source
                                ->whereHas('children', fn (Builder $run): Builder => $run->runningRecently())
                                ->orWhereIn($source->qualifyColumn('id'), McpAsyncJob::openTaskIds())
                        )
                )
        );
    }

    public function scopeStalled(Builder $query, int $minutes): Builder
    {
        return $query
            ->where('status', TaskStatusEnum::IN_PROGRESS->value)
            ->where('started_at', '<', now()->subMinutes($minutes))
            ->where('is_deleted', 0);
    }

    /** Its own tasks, and every task of a plan it runs. */
    public function scopeOfAgent(Builder $query, Agent $agent): Builder
    {
        return $query->where(
            fn (Builder $task): Builder => $task
                ->where('agent_id', $agent->getId())
                ->orWhereHas('plan', fn (Builder $plan): Builder => $plan->where('agent_id', $agent->getId()))
        );
    }

    /** In progress or parked with no agent on it or its plan: nothing will ever move it. */
    public function scopeHeldByNobody(Builder $query): Builder
    {
        return $query
            ->whereIn('status', [TaskStatusEnum::IN_PROGRESS->value, TaskStatusEnum::WAITING->value])
            ->whereNull('agent_id')
            ->whereHas('plan', fn (Builder $plan): Builder => $plan->whereNull('agent_id'))
            ->where('is_deleted', 0);
    }
}
