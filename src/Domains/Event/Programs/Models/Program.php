<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Models;

use Baka\Traits\SlugTrait;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Analytics\Reporting\Observers\ReportSourceObserver;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Models\BaseModel;
use Kanvas\Event\Programs\DataTransferObject\Program as ProgramData;
use Override;

/**
 * A package of events a person takes together, completed with all of them or with
 * `required_count` of them.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property string $name
 * @property bool $is_active
 * @property int|null $required_count
 */
#[ObservedBy([ReportSourceObserver::class])]
class Program extends BaseModel
{
    use SlugTrait;
    use UuidTrait;

    public const string EVENTS_TABLE = 'event_program_events';

    protected $table = 'event_programs';
    protected $guarded = [];
    protected ?int $eventsCount = null;

    #[Override]
    protected static function booted(): void
    {
        // In one statement, not CascadeSoftDeletes: that is a save and a ledger event per person
        // for rows nobody wrote by hand.
        static::deleted(fn (Program $program) => $program->progress()->toBase()->update(['is_deleted' => 1]));
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(
            Event::class,
            self::EVENTS_TABLE,
            'program_id',
            'event_id'
        )
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy(self::EVENTS_TABLE . '.position');
    }

    /**
     * @param array<int, Event> $events in display order
     */
    public function syncEvents(array $events): void
    {
        $positions = [];

        foreach (array_values($events) as $position => $event) {
            $positions[$event->getId()] = ['position' => $position];
        }

        $this->events()->sync($positions);
        $this->unsetRelation('events');
        $this->eventsCount = null;
    }

    public function fillFromData(ProgramData $data): void
    {
        $this->name = $data->name;
        $this->color = $data->color;
        $this->is_active = $data->isActive;
        $this->required_count = $data->requiredCount;
        $this->price = $data->price;
        $this->currency_id = $data->currency?->getId();
        $this->start_date = $data->startDate;
        $this->end_date = $data->endDate;
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currencies::class, 'currency_id');
    }

    public function progress(): HasMany
    {
        return $this->hasMany(ProgramProgress::class, 'program_id');
    }

    /**
     * How many of its events complete the program. Never more than it has, so a program that
     * lost an event stays completable.
     */
    public function requiredCount(): int
    {
        $total = $this->eventsCount ??= $this->relationLoaded('events')
            ? $this->events->count()
            : $this->events()->count();

        return $this->required_count === null ? $total : min((int) $this->required_count, $total);
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'is_deleted' => 'boolean',
            'is_active' => 'boolean',
            'required_count' => 'integer',
            'price' => 'float',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }
}
