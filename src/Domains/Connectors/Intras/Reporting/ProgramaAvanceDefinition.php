<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Reporting;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Reporting\Concerns\ReadsFlatReportTables;
use Kanvas\Analytics\Reporting\Contracts\RefreshableReportInterface;
use Kanvas\Analytics\Reporting\DataTransferObject\ReportColumn;
use Kanvas\Analytics\Reporting\Enums\ReportGrainEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Models\ProgramProgress;
use Kanvas\Event\Programs\Repositories\ProgramProgressRepository;
use Kanvas\Guild\Customers\Models\People;
use Override;

/**
 * Where each person stands in each set or specialization they have started: how many of its
 * events they hold, which ones are missing, and the day they complete it.
 *
 * `completa_el` is a date, not a "completed" flag: a flag would go stale the morning after the
 * last event with nothing to refresh the row. "Completed" is `completa_el <= today`.
 */
class ProgramaAvanceDefinition implements RefreshableReportInterface
{
    use ReadsFlatReportTables;

    private const int CHUNK = 500;

    public function __construct(private readonly int $appId = 0)
    {
    }

    #[Override]
    public function model(): string
    {
        return 'programa_avance';
    }

    #[Override]
    public function label(): string
    {
        return 'Avance de programa';
    }

    #[Override]
    public function grain(): ReportGrainEnum
    {
        return ReportGrainEnum::PERSON_PROGRAM;
    }

    #[Override]
    public function primaryKey(): string
    {
        return 'avance_id';
    }

    /**
     * @return array<int, ReportColumn>
     */
    #[Override]
    public function columns(): array
    {
        return [
            ReportColumn::integer('programa_id', 'Programa (id)', indexed: true),
            ReportColumn::string('programa', 255, 'Programa', indexed: true),
            ReportColumn::boolean('programa_activo', 'Programa activo', indexed: true),

            ReportColumn::integer('peoples_id', 'Ejecutivo (id)', indexed: true),
            ReportColumn::string('pa_code', 16, 'PA', indexed: true),
            ReportColumn::string('ejecutivo', 256, 'Ejecutivo'),
            ReportColumn::string('email', 255, 'Email'),
            ReportColumn::integer('empresa_id', 'Empresa (id)', indexed: true),
            ReportColumn::string('empresa', 255, 'Empresa'),

            ReportColumn::integer('eventos_inscritos', 'Eventos inscritos'),
            ReportColumn::integer('eventos_requeridos', 'Eventos requeridos'),
            ReportColumn::integer('eventos_faltantes', 'Eventos faltantes', indexed: true),
            ReportColumn::date('completa_el', 'Completa el', indexed: true),

            ReportColumn::jsonArray('eventos', 'CHAR(255)', 'Eventos inscritos (nombres)'),
            ReportColumn::jsonArray('faltantes', 'CHAR(255)', 'Eventos faltantes (nombres)'),

            // A person who dropped every event of the program, or a deleted program: the row
            // stays so an incremental refresh has something to overwrite.
            ReportColumn::boolean('esta_borrado', 'Ya no aplica', indexed: true),
        ];
    }

    /**
     * @param array<int, int>|null $ids
     *
     * @return iterable<array<string, mixed>>
     */
    #[Override]
    public function rowsFor(AppInterface $app, Companies $company, ?array $ids = null): iterable
    {
        $query = ProgramProgress::withTrashed()
            ->with([
                'program' => fn ($program) => $program->withTrashed(),
                'program.events',
            ])
            ->fromApp($app->getId())
            ->fromCompany($company->getId());

        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }

        $repository = new ProgramProgressRepository();

        foreach ($query->lazyById(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $people = $this->flatRows(
                'ejecutivo',
                'peoples_id',
                $chunk->pluck('people_id')->unique()->values()->all(),
                $company
            );

            foreach ($chunk->groupBy('program_id') as $rows) {
                /** @var Program|null $program */
                $program = $rows->first()->program;

                if ($program === null) {
                    continue;
                }

                $eventNames = $program->events->pluck('name', 'id');
                $held = $repository
                    ->registeredEvents($program, $rows->pluck('people_id')->all())
                    ->groupBy('people_id');

                foreach ($rows as $progress) {
                    yield $this->row(
                        $progress,
                        $program,
                        $people[(int) $progress->people_id] ?? null,
                        $eventNames,
                        ($held->get($progress->people_id) ?? new Collection())->pluck('event_id')
                    );
                }
            }
        }
    }

    /**
     * @return array<class-string, callable(object): array<int, int>>
     */
    #[Override]
    public function invalidatedBy(): array
    {
        return [
            ProgramProgress::class => fn (ProgramProgress $progress): array => [(int) $progress->getId()],
            Program::class => fn (Program $program): array => $this->progressIds(
                'program_id',
                $program->getId()
            ),
            People::class => fn (People $person): array => $this->progressIds('people_id', $person->getId()),
            // A renamed or deleted event changes the names and the required count of every row of
            // its programs, and the rebuild only refreshes rows whose count or date moved.
            Event::class => fn (Event $event): array => ProgramProgress::withTrashed()
                ->whereIn(
                    'program_id',
                    DB::connection('event')
                        ->table(Program::EVENTS_TABLE)
                        ->where('event_id', $event->getId())
                        ->select('program_id')
                )
                ->pluck('id')
                ->map(fn ($progressId): int => (int) $progressId)
                ->all(),
        ];
    }

    /**
     * @return array<int, int>
     */
    protected function progressIds(string $column, int $id): array
    {
        return ProgramProgress::withTrashed()
            ->where($column, $id)
            ->pluck('id')
            ->map(fn ($progressId): int => (int) $progressId)
            ->all();
    }

    /**
     * @param Collection<int, string> $eventNames the program's events, id => name
     * @param Collection<int, int> $heldEventIds
     *
     * @return array<string, mixed>
     */
    protected function row(
        ProgramProgress $progress,
        Program $program,
        ?object $person,
        Collection $eventNames,
        Collection $heldEventIds
    ): array {
        $gone = $progress->trashed() || $program->trashed();
        $heldIds = $gone ? [] : $heldEventIds->all();
        $held = $eventNames->only($heldIds);
        $required = $program->requiredCount();

        return [
            'avance_id' => (int) $progress->getId(),
            'companies_id' => (int) $progress->companies_id,

            'programa_id' => (int) $program->getId(),
            'programa' => $program->name,
            'programa_activo' => $program->is_active ? 1 : 0,

            'peoples_id' => (int) $progress->people_id,
            'pa_code' => $person?->pa_code,
            'ejecutivo' => $person?->nombre_completo,
            'email' => $person?->email,
            'empresa_id' => $person?->empresa_id,
            'empresa' => $person?->empresa,

            'eventos_inscritos' => $held->count(),
            'eventos_requeridos' => $required,
            'eventos_faltantes' => max(0, $required - $held->count()),
            'completa_el' => $gone ? null : $progress->completes_on?->toDateString(),

            'eventos' => $held->values()->all(),
            'faltantes' => $eventNames->except($heldIds)->values()->all(),

            'esta_borrado' => $gone ? 1 : 0,
        ];
    }
}
