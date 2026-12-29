<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Reporting\Concerns;

use Illuminate\Support\Facades\DB;
use Kanvas\Event\Programs\Models\Program;

trait ReadsProgramNames
{
    /**
     * @param array<int, int> $eventIds
     *
     * @return array<int, array<int, string>> event id => the programs it is part of
     */
    protected function programNamesByEvent(array $eventIds): array
    {
        $rows = DB::connection('event')
            ->table(Program::EVENTS_TABLE . ' as link')
            ->join('event_programs as program', 'program.id', '=', 'link.program_id')
            ->whereIn('link.event_id', $eventIds)
            ->where('program.is_deleted', 0)
            ->orderBy('program.name')
            ->get(['link.event_id', 'program.name']);

        $names = [];

        foreach ($rows as $row) {
            $names[(int) $row->event_id][] = (string) $row->name;
        }

        return $names;
    }

    /**
     * @param array<int, int> $peopleIds
     *
     * @return array<int, array<int, string>> people id => the programs they hold at least one event of
     */
    protected function programNamesByPerson(array $peopleIds): array
    {
        $rows = DB::connection('event')
            ->table('event_program_people as progress')
            ->join('event_programs as program', 'program.id', '=', 'progress.program_id')
            ->whereIn('progress.people_id', $peopleIds)
            ->where('progress.is_deleted', 0)
            ->where('program.is_deleted', 0)
            ->orderBy('program.name')
            ->get(['progress.people_id', 'program.name']);

        $names = [];

        foreach ($rows as $row) {
            $names[(int) $row->people_id][] = (string) $row->name;
        }

        return $names;
    }
}
