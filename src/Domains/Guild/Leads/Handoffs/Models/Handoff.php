<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Models;

use Baka\Traits\UuidTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResolutionTimingEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUrgencyEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUserRoleEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Models\BaseModel;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Models\Event as LedgerEvent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Override;

/**
 * One time a lead needed a person of the company, from the moment it was asked for until it is
 * resolved or cancelled. The person it is about is the lead's: there is no people column to drift.
 *
 * @property Lead $lead
 * @property HandoffPipelineStage $stage
 */
class Handoff extends BaseModel
{
    use UuidTrait;

    /** Every event of a handoff is written on its lead's ledger under this prefix. */
    public const string LEDGER_PREFIX = 'lead.handoff.';

    /**
     * The same free text `Lead` keeps off the public ledger channels: this model's own created and
     * updated rows carry it too.
     */
    public const array LEDGER_BROADCAST_HIDDEN_FIELDS = ['summary', 'need', 'need_evaluation', 'close_reason'];

    protected $table = 'handoffs';
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'urgency' => HandoffUrgencyEnum::class,
            'due_at' => 'datetime',
            'initial_urgency' => HandoffUrgencyEnum::class,
            'initial_due_at' => 'datetime',
            'reminders_count' => 'int',
            'escalated_at' => 'datetime',
            'managers_alerted_at' => 'datetime',
            'resolution_timing' => HandoffResolutionTimingEnum::class,
            'late_by_minutes' => 'int',
            'need_met' => 'boolean',
            'need_evaluated_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'action_taken_at' => 'datetime',
            'resolved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_deleted' => 'boolean',
        ];
    }

    /** One open handoff per lead: a second request is a reminder on it, never a second handoff. */
    public static function openKey(Lead $lead): string
    {
        return $lead->apps_id . ':' . $lead->getKey();
    }

    public static function openFor(Lead $lead): ?self
    {
        return self::query()->where('open_key', self::openKey($lead))->first();
    }

    /**
     * Anyone on the handoff can answer it and move it; nobody else can.
     *
     * @throws ValidationException
     */
    public function participant(Users $user): HandoffUser
    {
        return $this->users()->where('users_id', $user->getId())->first()
            ?? throw new ValidationException('You are not on this handoff.');
    }

    /**
     * @return Collection<int, Users>
     */
    public function managers(): Collection
    {
        return Users::query()
            ->whereIn('id', $this->users()->where('role', HandoffUserRoleEnum::MANAGER->value)->pluck('users_id'))
            ->get()
            ->toBase();
    }

    public function scopeIsOpenIs(Builder $query, bool $open): Builder
    {
        return $open ? $query->whereNotNull('open_key') : $query->whereNull('open_key');
    }

    public function isOpen(): bool
    {
        return $this->open_key !== null;
    }

    /** Whether it reached another stage after someone read it: what they concluded is about the stage it left. */
    public function movedAfter(CarbonInterface $readAt): bool
    {
        return array_any(
            HandoffStageKindEnum::cases(),
            fn (HandoffStageKindEnum $kind): bool => $kind->timestampColumn() !== null
                && $this->{$kind->timestampColumn()}?->greaterThan($readAt) === true
        );
    }

    public function scopeIsOverdueIs(Builder $query, bool $overdue): Builder
    {
        return $overdue
            ? $query->whereNotNull('open_key')->where('due_at', '<', now())
            : $query->where(
                fn (Builder $q) => $q->whereNull('open_key')
                    ->orWhere('due_at', '>=', now())
                    ->orWhereNull('due_at')
            );
    }

    /** Still open after the time a person had to resolve it. */
    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->due_at !== null && $this->due_at->isPast();
    }

    /** How long a person had, from the moment it was generated to the deadline in force. */
    public function expectedMinutes(): ?int
    {
        return $this->due_at === null ? null : (int) round($this->created_at->diffInMinutes($this->due_at));
    }

    /**
     * Everything that happened to it, oldest first. The ledger is on another connection and a lead's
     * events carry the handoff they belong to in their payload, so this is a query and not a relation.
     *
     * @return EloquentCollection<int, LedgerEvent>
     */
    public function history(): EloquentCollection
    {
        return LedgerEvent::query()
            ->fromApp((int) $this->apps_id)
            ->where('source_entity_type', Lead::class)
            ->where('source_entity_id', $this->leads_id)
            ->where('event_type', 'like', self::LEDGER_PREFIX . '%')
            ->where('payload->handoff_id', $this->getKey())
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'leads_id');
    }

    public function people(): HasOneThrough
    {
        return $this->hasOneThrough(
            People::class,
            Lead::class,
            'id',
            'id',
            'leads_id',
            'people_id'
        );
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(HandoffPipeline::class, 'handoff_pipeline_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(HandoffPipelineStage::class, 'handoff_pipeline_stage_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(HandoffUser::class, 'handoff_id')->where('is_deleted', 0);
    }

    /** The lead owner it was generated for. */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'users_id');
    }

    public function generatedByAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'generated_by_agent_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'closed_by_users_id');
    }
}
