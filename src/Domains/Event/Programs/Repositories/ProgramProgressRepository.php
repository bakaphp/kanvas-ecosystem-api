<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Repositories;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Event\Programs\Models\Program;

class ProgramProgressRepository
{
    /**
     * The one definition of "this person has this event of the program": a live registration
     * whose type counts as attendance, on a version that is neither deleted nor cancelled.
     *
     * One row per person and event, with when that event ends for them (the earliest version
     * they hold; the registration date when the version has no dates). Keyed on the person, not
     * the participant: after a merge one person owns several participant rows.
     *
     * @param array<int, int>|null $peopleIds only these people; everyone in the program when null
     *
     * @return Collection<int, object{people_id: int, event_id: int, ends_at: string}>
     */
    public function registeredEvents(Program $program, ?array $peopleIds = null): Collection
    {
        $notCancelled = fn (string $status): string => sprintf(
            '(%1$s.id IS NULL OR %2$s <> ?)',
            $status,
            EventStatus::cancelledKeySql($status)
        );

        return DB::connection('event')
            ->table(Program::EVENTS_TABLE . ' as program_event')
            ->join('events as event', 'event.id', '=', 'program_event.event_id')
            ->join('event_versions as version', 'version.event_id', '=', 'event.id')
            ->join('event_version_participants as registration', 'registration.event_version_id', '=', 'version.id')
            ->join('participants as participant', 'participant.id', '=', 'registration.participant_id')
            ->leftJoin('participant_types as type', 'type.id', '=', 'registration.participant_type_id')
            ->leftJoin('event_statuses as event_status', 'event_status.id', '=', 'event.event_status_id')
            ->leftJoin('event_statuses as version_status', 'version_status.id', '=', 'version.event_status_id')
            ->where('program_event.program_id', $program->getId())
            ->where('event.is_deleted', 0)
            ->where('version.is_deleted', 0)
            ->where('registration.is_deleted', 0)
            ->where('participant.is_deleted', 0)
            ->where('participant.apps_id', $program->apps_id)
            ->where('participant.companies_id', $program->companies_id)
            ->where('participant.people_id', '>', 0)
            ->where(
                fn (Builder $type) => $type
                    ->whereNull('type.id')
                    ->orWhere('type.counts_as_attendance', 1)
            )
            ->whereRaw($notCancelled('event_status'), [EventStatus::cancelledKey()])
            ->whereRaw($notCancelled('version_status'), [EventStatus::cancelledKey()])
            ->when(
                $peopleIds !== null,
                fn (Builder $query) => $query->whereIn('participant.people_id', $peopleIds)
            )
            ->groupBy('participant.people_id', 'program_event.event_id')
            ->selectRaw(
                'participant.people_id, program_event.event_id, '
                . 'MIN(COALESCE(version.end_at, version.start_at, registration.created_at)) as ends_at'
            )
            ->get();
    }
}
