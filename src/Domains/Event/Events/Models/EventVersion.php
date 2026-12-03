<?php

declare(strict_types=1);

namespace Kanvas\Event\Events\Models;

use Baka\Casts\Json;
use Baka\Traits\DynamicSearchableTrait;
use Baka\Traits\HasLightHouseCache;
use Baka\Traits\SlugTrait;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Kanvas\Analytics\Reporting\Observers\ReportSourceObserver;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Contracts\ReadableAtLocation;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Event\Events\Observers\EventVersionObserver;
use Kanvas\Event\Models\BaseModel;
use Kanvas\Event\Participants\Models\Participant;
use Kanvas\Event\Participants\Models\ParticipantPass;
use Kanvas\Event\Participants\Models\ParticipantType;
use Kanvas\Exceptions\ModelNotFoundException as KanvasModelNotFoundException;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Follows\Traits\FollowersTrait;
use Kanvas\Social\Tags\Traits\HasTagsTrait;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Repositories\UsersRepository;
use Kanvas\Workflow\Traits\CanUseWorkflow;
use Override;
use Spatie\LaravelData\DataCollection;

#[ObservedBy([EventVersionObserver::class, ReportSourceObserver::class])]
class EventVersion extends BaseModel implements ReadableAtLocation
{
    use CanUseWorkflow;
    use DynamicSearchableTrait {
        search as public traitSearch;
    }
    use FollowersTrait;
    use HasLightHouseCache;
    use HasTagsTrait;
    use SlugTrait;
    use UuidTrait;

    protected $table = 'event_versions';
    protected $guarded = [];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function eventStatus(): BelongsTo
    {
        return $this->belongsTo(EventStatus::class);
    }

    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->whereDoesntHave('event.eventStatus', fn (Builder $status) => $status->cancelled());
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->notDeleted()->notCancelled();
    }

    public function scopeDaysOfEvent(Builder $query, int $eventId): Builder
    {
        return $query
            ->live()
            ->where('event_id', $eventId)
            ->whereNull('time_slot_id')
            ->orderBy('start_at');
    }

    public function scopeByReference(Builder $query, string $reference): Builder
    {
        return $query->where($this->qualifyColumn('reference'), strtoupper(trim($reference)));
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(TimeSlots::class, 'time_slot_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currencies::class, 'currency_id');
    }

    public function dates(): HasMany
    {
        return $this->hasMany(EventVersionDate::class);
    }

    /**
     * Whose calendar the appointment is on is the user of its date rows: availability and the
     * double-booking guard both read them. The version carries the same user because addDates()
     * writes new dates under it.
     */
    public function assignTo(UserInterface $user): void
    {
        if ((int) $this->users_id === (int) $user->getId()) {
            return;
        }

        $this->update(['users_id' => $user->getId()]);
        $this->dates()->update(['users_id' => $user->getId()]);
        $this->unsetRelation('user');
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(Participant::class, 'event_version_participants')
        ->withPivot(['ticket_price', 'discount', 'invoice_date', 'metadata', 'participant_type_id'])
        ->withTimestamps();
    }

    public function eventVersionParticipants(): HasMany
    {
        return $this->hasMany(EventVersionParticipant::class, 'event_version_id');
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(EventReminder::class, 'event_version_id');
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'metadata' => Json::class,
            'agenda' => Json::class,
            'start_at' => 'datetime',
            'end_at' => 'datetime',
        ];
    }

    public function getNextEventVersion(Event $event): int
    {
        return $this->where('event_id', $event->getId())->max('version') + 1;
    }

    public function addDates(DataCollection $dates): void
    {
        collect($dates)->each(function ($date) {
            $this->dates()->firstOrCreate([
                'event_date' => $date['date'],
                'users_id' => $this->users_id,
                'start_time' => $date['start_time'],
                'end_time' => $date['end_time'],
            ]);
        });
    }

    /**
     * `$asNew` gives a second booking by the same person its own row; reusing the first would let
     * whoever releases the second take the first one with it.
     */
    public function addParticipant(Participant $participant, bool $asNew = false): EventVersionParticipant
    {
        $participantType = ParticipantType::firstOrCreate(
            [
                'name' => 'Attendee',
                'apps_id' => $this->apps_id,
                'companies_id' => $this->companies_id,
            ],
            [
                'users_id' => $this->users_id,
            ]
        );

        $eventVersionParticipant = $asNew ? null : EventVersionParticipant::withTrashed() // includes soft-deleted records
            ->where('event_version_id', $this->getId())
            ->where('participant_id', $participant->getId())
            ->where('participant_type_id', $participantType->getId())
            ->orderBy('is_deleted') // an active row wins over restoring a released one
            ->orderBy('id')
            ->first();

        if ($eventVersionParticipant) {
            // Restore if it was soft deleted and update 'is_deleted' to 0
            $eventVersionParticipant->restore();
            $eventVersionParticipant->is_deleted = 0;
            $eventVersionParticipant->save();
        } else {
            // Create a new record if no existing one is found
            $eventVersionParticipant = EventVersionParticipant::create([
                'event_version_id' => $this->getId(),
                'participant_id' => $participant->getId(),
                'participant_type_id' => $participantType->getId(),
                'is_deleted' => 0,
            ]);
        }

        return $eventVersionParticipant;
    }

    public function removeParticipant(Participant $participant, ?int $eventVersionParticipantId = null): bool
    {
        $eventVersionParticipant = EventVersionParticipant::where('event_version_id', $this->getId())
             ->where('participant_id', $participant->getId())
             ->when(
                 $eventVersionParticipantId !== null,
                 fn ($query) => $query->whereKey($eventVersionParticipantId)
             )
             ->first();

        if ($eventVersionParticipant) {
            $eventVersionParticipant->delete();

            return true;
        }

        return false;
    }

    public function incrementAttendees(): void
    {
        $this->total_attendees++;
        $this->saveOrFail();
    }

    public function decrementAttendees(): void
    {
        $this->total_attendees--;
        $this->saveOrFail();
    }

    public function getStringIdAttribute(): string
    {
        return (string) $this->id;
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

    public function notes(): HasOne
    {
        return $this->hasOne(Channel::class, 'entity_id', 'string_id')
            ->where('entity_namespace', self::class)
            ->where('name', ChannelNameEnum::NOTES->value);
    }

    public function aiSession(): HasMany
    {
        return $this->hasMany(Session::class, 'entity_id', 'string_id')
            ->where('entity_namespace', self::class);
    }

    #[Override]
    public function getGraphTypeName(): string
    {
        return 'EventVersion';
    }

    public function getMaxCapacity(): ?int
    {
        $metadata = $this->metadata;
        if (! is_array($metadata)) {
            return null;
        }

        return isset($metadata['max_capacity']) ? (int) $metadata['max_capacity'] : null;
    }

    public function isManagedBy(UserInterface $user): bool
    {
        if ($this->users_id === $user->getId()) {
            return true;
        }

        if (! $user->isAdmin()) {
            return false;
        }

        try {
            UsersRepository::belongsToCompany($user, $this->company);

            return true;
        } catch (KanvasModelNotFoundException) {
            return false;
        }
    }

    public function getPassCode(): ?string
    {
        return $this->isManagedByCurrentUser() ? $this->plainBookingPassCode() : null;
    }

    public function getVisibleReference(): ?string
    {
        return $this->isManagedByCurrentUser() ? $this->reference : null;
    }

    private function isManagedByCurrentUser(): bool
    {
        $user = auth()->user();

        return $user !== null && $this->isManagedBy($user);
    }

    public function plainBookingPassCode(): ?string
    {
        $pass = ParticipantPass::query()
            ->where('event_version_id', $this->getId())
            ->activeBookingPass()
            ->first();

        return $pass ? decrypt($pass->code) : null;
    }

    public function searchableAs(): string
    {
        $app = $this->app ?? app(Apps::class);
        $customIndex = $app->get('app_custom_event_version_index') ?? null;

        return config('scout.prefix') . ($customIndex ?? 'event_version_index');
    }

    public function toSearchableArray(): array
    {
        return [
            'objectID' => (string) $this->id,
            'id' => (string) $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'start_at' => $this->start_at?->toIso8601String(),
            'end_at' => $this->end_at?->toIso8601String(),
            'start_at_timestamp' => $this->start_at?->timestamp,
            'end_at_timestamp' => $this->end_at?->timestamp,
            'config' => $this->metadata,
            'apps_id' => $this->apps_id,
            'companies_id' => $this->companies_id,
        ];
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [
                    'name' => 'objectID',
                    'type' => 'string',
                ],
                [
                    'name' => 'id',
                    'type' => 'string',
                ],
                [
                    'name' => 'uuid',
                    'type' => 'string',
                ],
                [
                    'name' => 'name',
                    'type' => 'string',
                ],
                [
                    'name' => 'slug',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'description',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'start_at',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'end_at',
                    'type' => 'string',
                    'optional' => true,
                ],
                [
                    'name' => 'start_at_timestamp',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'end_at_timestamp',
                    'type' => 'int64',
                    'optional' => true,
                ],
                [
                    'name' => 'config',
                    'type' => 'object',
                    'optional' => true,
                ],
                [
                    'name' => 'apps_id',
                    'type' => 'int64',
                ],
                [
                    'name' => 'companies_id',
                    'type' => 'int64',
                    'facet' => true,
                ],
            ],
            'enable_nested_fields' => true,
        ];
    }

    #[Override]
    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public static function search($query = '', $callback = null)
    {
        $query = self::traitSearch($query, $callback)->where('apps_id', app(Apps::class)->getId());
        $user = auth()->user();

        $locationCompany = $user instanceof UserInterface ? LocationContext::readableCompany(static::class, $user) : null;

        if ($locationCompany !== null) {
            $query->where('companies_id', $locationCompany->getId());
        } elseif ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $query->where('companies_id', $user->getCurrentCompany()->getId());
        }

        if ($query->model->isTypesense()) {
            $query->options(['query_by' => 'name,slug,description']);
        }

        return $query;
    }
}
