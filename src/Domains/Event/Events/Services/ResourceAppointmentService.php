<?php

declare(strict_types=1);

namespace Kanvas\Event\Events\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Throwable;

/**
 * The appointments booked for one record (a lead). An appointment is where its latest live version
 * says it is: older versions are what it was moved from.
 */
class ResourceAppointmentService
{
    /**
     * @return Collection<int, Event> newest first, each with its latest live version and that version's dates
     */
    public static function for(Model $resource, int $limit = 20): Collection
    {
        return Event::query()
            ->where('resources_id', $resource->getKey())
            ->where('resources_type', $resource->getMorphClass())
            ->where('is_deleted', 0)
            ->with([
                'versions' => fn ($query) => $query->where('is_deleted', 0)->orderByDesc('id')->limit(1),
                'versions.dates' => fn ($query) => $query->where('is_deleted', 0)
                    ->orderBy('event_date')
                    ->orderBy('start_time'),
                'eventStatus',
            ])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public static function startsAt(Event $event, string $timezone): ?Carbon
    {
        return self::momentOf($event, 'start_time', $timezone);
    }

    public static function endsAt(Event $event, string $timezone): ?Carbon
    {
        return self::momentOf($event, 'end_time', $timezone);
    }

    /**
     * Still to come and not cancelled: what a new booking for the same record would sit next to.
     *
     * @return Collection<int, Event> soonest first
     */
    public static function upcoming(Model $resource, string $timezone): Collection
    {
        $now = Carbon::now($timezone);

        return self::for($resource)
            ->filter(
                fn (Event $event): bool => $event->eventStatus?->name !== EventStatusEnum::CANCELLED->value
                    && self::startsAt($event, $timezone)?->greaterThanOrEqualTo($now) === true
            )
            ->sortBy(fn (Event $event): int => self::startsAt($event, $timezone)->getTimestamp())
            ->values();
    }

    private static function momentOf(Event $event, string $timeColumn, string $timezone): ?Carbon
    {
        $date = $event->versions->first()?->dates->first();

        if ($date?->event_date === null || $date->{$timeColumn} === null) {
            return null;
        }

        try {
            return Carbon::parse($date->event_date->format('Y-m-d') . ' ' . $date->{$timeColumn}, $timezone);
        } catch (Throwable) {
            return null;
        }
    }
}
