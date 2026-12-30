<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Client;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Connectors\Intras\Mappers\RegistrationMapper;
use Kanvas\Connectors\Intras\Support\LegacyIdMap;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Programs\Models\Program;
use stdClass;

/**
 * SIPGO's sets and specializations (`programs` + `programs_events`) as Event programs.
 *
 * A program has no agency in SIPGO; its events do. It lands in the company whose events it
 * groups, so the event map is the agency filter. Runs after the events import.
 *
 * `required_count` is never written: SIPGO has no such column, it is set in Kanvas and has to
 * survive every re-import.
 */
class PullProgramsFromIntrasAction
{
    private const string ACTIVE_STATUS = 'ACTIVO';

    public function __construct(
        protected AppInterface $app,
        protected Companies $company,
        protected UserInterface $user,
    ) {
    }

    /**
     * @return array{programs: int, events: int, removed: int}
     */
    public function execute(): array
    {
        $client = new Client($this->app);
        $counts = [
            'programs' => 0,
            'events' => 0,
            'removed' => 0,
        ];

        $eventsByLegacyId = $this->eventsByLegacyId();

        if ($eventsByLegacyId->isEmpty()) {
            return $counts;
        }

        $rows = $client->table('programs as program')
            ->leftJoin('programs_statuses as status', 'status.id', '=', 'program.programs_statuses_id')
            ->where('program.is_deleted', 0)
            ->orderBy('program.id')
            ->get(['program.*', 'status.name as status_name']);

        [$linkedEvents, $withLinks] = $this->linkedEvents($client, $eventsByLegacyId);
        $programIds = LegacyIdMap::load(Program::class, CustomFieldEnum::INTRAS_PROGRAM_ID, $this->company);
        $currencyIds = PullEventsFromIntrasAction::loadCurrencyMap($client, null);

        foreach ($rows as $row) {
            $legacyId = (int) $row->id;
            $events = $linkedEvents[$legacyId] ?? [];
            $emptiedInSipgo = $withLinks !== []
                && isset($programIds[$legacyId])
                && ! isset($withLinks[$legacyId]);

            // None of its events belong to this company: another agency's program, or an events
            // import that has not run, so there is nothing to write. Unless it is ours and SIPGO
            // itself took every event off it.
            if ($events === [] && ! $emptiedInSipgo) {
                continue;
            }

            // One transaction: a program saved without its SIPGO id is one the next run cannot
            // find, and would import a second time.
            $programId = $programIds[$legacyId] ?? null;

            DB::connection('event')->transaction(function () use ($row, $programId, $currencyIds, $events): void {
                $program = $this->store($row, $programId, $currencyIds);
                $program->syncEvents($events);
                // Saved again with its events: `saved` is what sends their rows to the reports.
                $program->saveOrFail();
            });

            $counts['programs']++;
            $counts['events'] += count($events);
        }

        // An empty read is a broken feed, not forty deleted programs.
        if ($rows->isNotEmpty()) {
            $counts['removed'] = $this->removeGone($programIds, $rows->pluck('id')->all());
        }

        return $counts;
    }

    /**
     * @param array<int, int|null> $currencyIds
     */
    protected function store(stdClass $row, ?int $programId, array $currencyIds): Program
    {
        // Trashed too: a program deleted in SIPGO and then restored there comes back as itself.
        $program = $programId === null
            ? null
            : $this->tenantPrograms()->withTrashed()->where('id', $programId)->first();
        $isNew = $program === null;

        if ($isNew) {
            $program = new Program();
            $program->apps_id = $this->app->getId();
            $program->companies_id = $this->company->getId();
            $program->users_id = $this->user->getId();
            $program->created_at = $row->created_at;
        }

        $program->name = trim((string) $row->name);
        $program->color = Str::trimToNull((string) $row->color);
        $program->is_active = mb_strtoupper(trim((string) $row->status_name)) === self::ACTIVE_STATUS;
        $program->price = $row->price === null ? null : (float) $row->price;
        $program->currency_id = $currencyIds[(int) $row->currencies_id] ?? null;
        $program->start_date = RegistrationMapper::dateOrNull($row->start_date);
        $program->end_date = RegistrationMapper::dateOrNull($row->end_date);
        $program->is_deleted = false;
        $program->saveOrFail();

        if ($isNew) {
            $program->set(CustomFieldEnum::INTRAS_PROGRAM_ID->value, (int) $row->id);
        }

        return $program;
    }

    /**
     * @return Collection<int, Event> the company's live events, keyed by SIPGO id
     */
    protected function eventsByLegacyId(): Collection
    {
        $eventIds = LegacyIdMap::load(Event::class, CustomFieldEnum::INTRAS_EVENT_ID, $this->company);

        $events = Event::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->whereIn('id', array_values($eventIds))
            ->get()
            ->keyBy('id');

        return new Collection($eventIds)
            ->map(fn (int $eventId): ?Event => $events->get($eventId))
            ->filter();
    }

    /**
     * @param Collection<int, Event> $eventsByLegacyId
     *
     * @return array{0: array<int, array<int, Event>>, 1: array<int, true>} SIPGO program id => its
     *         events of this company in SIPGO's order, and the SIPGO ids with any live link at all
     */
    protected function linkedEvents(Client $client, Collection $eventsByLegacyId): array
    {
        $linked = [];
        $withLinks = [];

        $links = $client->table('programs_events')
            ->where('is_deleted', 0)
            ->orderBy('id')
            ->get(['programs_id', 'events_id']);

        foreach ($links as $link) {
            $withLinks[(int) $link->programs_id] = true;
            $event = $eventsByLegacyId->get((int) $link->events_id);

            if ($event !== null) {
                $linked[(int) $link->programs_id][$event->getId()] = $event;
            }
        }

        return [array_map(array_values(...), $linked), $withLinks];
    }

    /**
     * @param array<int, int> $programIds SIPGO id => Kanvas id, of every program imported so far
     * @param array<int, int|string> $liveLegacyIds
     */
    protected function removeGone(array $programIds, array $liveLegacyIds): int
    {
        $gone = array_diff_key($programIds, array_flip(array_map(intval(...), $liveLegacyIds)));
        $removed = 0;

        foreach ($this->tenantPrograms()->whereIn('id', array_values($gone))->get() as $program) {
            $program->delete();
            $removed++;
        }

        return $removed;
    }

    /**
     * @return Builder<Program>
     */
    protected function tenantPrograms(): Builder
    {
        return Program::query()->fromApp($this->app->getId())->fromCompany($this->company->getId());
    }
}
