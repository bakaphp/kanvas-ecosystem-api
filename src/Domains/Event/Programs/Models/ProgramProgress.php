<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Models\BaseModel;
use Kanvas\Event\Programs\Repositories\ProgramProgressRepository;
use Kanvas\Guild\Customers\Models\People;
use Override;

/**
 * How far one person is in one program. Written only by RebuildProgramProgressAction, from
 * registrations: nothing edits a row by hand. A person who drops out of the program keeps the
 * row, flagged deleted, and gets it back if they register again.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $program_id
 * @property int $people_id
 * @property int $registered_count
 * @property Carbon|null $completes_on
 */
class ProgramProgress extends BaseModel
{
    protected $table = 'event_program_people';
    protected $guarded = [];

    /** @var array<string, Collection<int, Event>>|null keyed taken, scheduled, pending */
    protected ?array $eventsByState = null;

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'people_id');
    }

    public function requiredCount(): int
    {
        return $this->program->requiredCount();
    }

    public function pendingCount(): int
    {
        return max(0, $this->requiredCount() - (int) $this->registered_count);
    }

    /**
     * `completes_on` is the day the last required event ends, so it can still be ahead: a person
     * registered for every event has not completed the program until that day comes.
     */
    public function isCompleted(): bool
    {
        return $this->completes_on !== null && $this->completes_on->lte(Carbon::today());
    }

    /**
     * @return Collection<int, Event>
     */
    public function takenEvents(): Collection
    {
        return $this->eventsByState()['taken'];
    }

    /**
     * @return Collection<int, Event>
     */
    public function scheduledEvents(): Collection
    {
        return $this->eventsByState()['scheduled'];
    }

    /**
     * @return Collection<int, Event>
     */
    public function pendingEvents(): Collection
    {
        return $this->eventsByState()['pending'];
    }

    /**
     * @return array{taken: Collection<int, Event>, scheduled: Collection<int, Event>, pending: Collection<int, Event>}
     */
    protected function eventsByState(): array
    {
        if ($this->eventsByState !== null) {
            return $this->eventsByState;
        }

        $endsAt = new ProgramProgressRepository()
            ->registeredEvents($this->program, [(int) $this->people_id])
            ->pluck('ends_at', 'event_id');
        $now = Carbon::now();

        $events = $this->program->events->groupBy(function (Event $event) use ($endsAt, $now): string {
            if (! $endsAt->has($event->getId())) {
                return 'pending';
            }

            return Carbon::parse($endsAt->get($event->getId()))->lte($now) ? 'taken' : 'scheduled';
        });

        return $this->eventsByState = [
            'taken' => $events->get('taken', new Collection())->values(),
            'scheduled' => $events->get('scheduled', new Collection())->values(),
            'pending' => $events->get('pending', new Collection())->values(),
        ];
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'is_deleted' => 'boolean',
            'registered_count' => 'integer',
            'completes_on' => 'date:Y-m-d',
        ];
    }
}
