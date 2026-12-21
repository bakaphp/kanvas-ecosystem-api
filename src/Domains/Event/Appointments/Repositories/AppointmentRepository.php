<?php

declare(strict_types=1);

namespace Kanvas\Event\Appointments\Repositories;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Enums\EventTypeEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * An appointment is an Event of the `Appointment` type with a lead or a person on it. Where it came
 * from (booked here, mirrored from a CRM) is not part of that.
 */
class AppointmentRepository
{
    /**
     * The company's appointments whose latest version starts between the two instants.
     *
     * @param Closure(Builder): mixed $constrain
     *
     * @return Collection<int, Event>
     */
    public static function startingBetween(
        Apps $app,
        Companies $company,
        Carbon $from,
        Carbon $to,
        Closure $constrain
    ): Collection {
        return Event::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->ofType(EventTypeEnum::APPOINTMENT)
            ->tap($constrain)
            ->whereHas(
                'versions',
                fn (Builder $version) => $version
                    ->where('start_at', '>=', $from->copy()->utc())
                    ->where('start_at', '<', $to->copy()->utc())
            )
            ->get()
            // The query takes an Event on any of its versions; the appointment's day is its latest one.
            ->filter(function (Event $event) use ($from, $to): bool {
                $start = $event->startsAt();

                return $start !== null && $start->gte($from) && $start->lt($to);
            })
            ->filter(fn (Event $event): bool => self::attendeeOf($event) !== null)
            ->values();
    }

    /**
     * @return Collection<int, Event>
     */
    public static function missedBetween(
        Apps $app,
        Companies $company,
        Carbon $from,
        Carbon $to
    ): Collection {
        return self::startingBetween(
            $app,
            $company,
            $from,
            $to,
            fn (Builder $events) => $events->whereStatusIn([EventStatusEnum::MISSED])
        );
    }

    /**
     * The attendee's appointments still open that start at that instant, whichever way the Event carries
     * the attendee: a booking made here can hold it only as the primary resource.
     *
     * @return Collection<int, Event>
     */
    public static function openStartingAt(Lead|People $attendee, Carbon $start): Collection
    {
        $isAttendee = fn (Builder $query) => $query
            ->where('resources_type', $attendee::class)
            ->where('resources_id', $attendee->getId());

        return Event::query()
            ->fromApp($attendee->app)
            ->fromCompany($attendee->company)
            ->notDeleted()
            ->ofType(EventTypeEnum::APPOINTMENT)
            ->whereStatusNotIn(EventStatusEnum::finished())
            ->where(fn (Builder $event) => $event->where($isAttendee)->orWhereHas('resources', $isAttendee))
            ->whereHas('versions', fn (Builder $version) => $version->where('start_at', $start->copy()->utc()))
            ->get()
            ->filter(fn (Event $event): bool => $event->startsAt()?->equalTo($start) ?? false)
            ->values();
    }

    /**
     * Who the appointment is with: the lead when the Event carries one, else the person.
     */
    public static function attendeeOf(Event $event): Lead|People|null
    {
        $attendee = $event->linkedResource(Lead::class) ?? $event->linkedResource(People::class);

        return $attendee instanceof Lead || $attendee instanceof People ? $attendee : null;
    }
}
