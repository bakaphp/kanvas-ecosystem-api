<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Kanvas\Analytics\Reporting\Contracts\RefreshableReportInterface;
use Kanvas\Analytics\Reporting\Jobs\RefreshReportRowsJob;
use Kanvas\Analytics\Reporting\Services\ReportQueryService;
use Kanvas\Analytics\Reporting\Services\ReportRefreshService;
use Kanvas\Analytics\Reporting\Services\ReportSchemaService;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Intras\Reporting\EjecutivoDefinition;
use Kanvas\Connectors\Intras\Reporting\EventoVersionDefinition;
use Kanvas\Connectors\Intras\Reporting\InscripcionDefinition;
use Kanvas\Connectors\Intras\Reporting\ProgramaAvanceDefinition;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Event\Events\Models\EventVersionParticipant;
use Kanvas\Event\Programs\Actions\RebuildProgramProgressAction;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Models\ProgramProgress;
use Kanvas\Event\Support\Setup;
use Kanvas\Guild\Customers\Models\People;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Intras\Concerns\SeedsIntrasFlatTables;
use Tests\Event\Concerns\BuildsEventPrograms;
use Tests\TestCase;

/**
 * Programs in the flat reporting tables. Serial because the fan-out tests switch the connector
 * on through an app setting in shared Redis.
 *
 * The connector stays off while the fixtures are built: with it on, every save here would write
 * a flat row through the sync queue, into a connection no test rolls back.
 */
#[Group('serial')]
final class ProgramReportsTest extends TestCase
{
    use BuildsEventPrograms;
    use DatabaseTransactions;
    use SeedsIntrasFlatTables;

    protected $apps;
    protected $user;
    protected $company;

    private Event $taken;
    private Event $missing;
    private Program $program;
    private People $person;
    private EventVersion $version;
    private EventVersionParticipant $registration;
    private ProgramProgress $progress;

    /** @var array<int, array{definition: RefreshableReportInterface, ids: array<int, int>}> */
    private array $refreshed = [];

    protected function connectionsToTransact(): array
    {
        return [null, 'event', 'crm'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->apps = app(Apps::class);
        $this->user = static::$cachedUser;
        $this->company = $this->user->getCurrentCompany();

        new Setup($this->apps, $this->user, $this->company)->run();

        $this->taken = $this->createEvent();
        $this->missing = $this->createEvent();
        $this->program = $this->createProgram([$this->taken, $this->missing]);
        $this->person = $this->createPerson();
        $this->version = $this->versionEndingOn($this->taken, Carbon::now()->subMonth());
        $this->registration = $this->register($this->person, $this->version);

        new RebuildProgramProgressAction($this->program)->execute();
        $this->progress = $this->progressOf($this->program, $this->person);
    }

    protected function tearDown(): void
    {
        $this->disableIntrasReporting();

        $schema = new ReportSchemaService();

        foreach ($this->refreshed as ['definition' => $definition, 'ids' => $ids]) {
            $schema->connection()
                ->table($schema->tableFor($definition, $this->apps->getId()))
                ->whereIn($definition->primaryKey(), $ids)
                ->delete();
        }

        parent::tearDown();
    }

    public function test_a_progress_row_says_what_is_held_and_what_is_missing(): void
    {
        $this->refresh(new EjecutivoDefinition($this->apps->getId()), $this->person->getId());
        $row = $this->refresh(new ProgramaAvanceDefinition($this->apps->getId()), $this->progress->getId());

        $this->assertSame($this->program->name, $row->programa);
        $this->assertSame((int) $this->person->getId(), (int) $row->peoples_id);
        $this->assertSame($this->person->name, $row->ejecutivo);
        $this->assertSame(1, (int) $row->eventos_inscritos);
        $this->assertSame(2, (int) $row->eventos_requeridos);
        $this->assertSame(1, (int) $row->eventos_faltantes);
        $this->assertNull($row->completa_el);
        $this->assertSame([$this->taken->name], json_decode((string) $row->eventos, true));
        $this->assertSame([$this->missing->name], json_decode((string) $row->faltantes, true));
        $this->assertSame(0, (int) $row->esta_borrado);
    }

    public function test_a_person_who_dropped_out_keeps_a_row_flagged_as_gone(): void
    {
        $definition = new ProgramaAvanceDefinition($this->apps->getId());
        $this->refresh($definition, $this->progress->getId());

        $this->registration->is_deleted = true;
        $this->registration->saveQuietly();
        new RebuildProgramProgressAction($this->program)->execute();

        $row = $this->refresh($definition, $this->progress->getId());

        $this->assertSame(1, (int) $row->esta_borrado);
        $this->assertSame(0, (int) $row->eventos_inscritos);
        $this->assertEmpty(json_decode((string) $row->eventos, true));
    }

    public function test_a_deleted_program_lists_every_event_as_missing(): void
    {
        $definition = new ProgramaAvanceDefinition($this->apps->getId());
        $this->program->delete();

        $row = $this->refresh($definition, $this->progress->getId());
        $missing = json_decode((string) $row->faltantes, true);

        $this->assertSame(1, (int) $row->esta_borrado);
        $this->assertEmpty(json_decode((string) $row->eventos, true));
        $this->assertCount((int) $row->eventos_faltantes, $missing);
        $this->assertEqualsCanonicalizing([$this->taken->name, $this->missing->name], $missing);
    }

    public function test_a_version_and_its_registrations_name_the_programs_of_their_event(): void
    {
        // `inscripcion` reads the flat `ejecutivo`, so that table has to exist first.
        $this->refresh(new EjecutivoDefinition($this->apps->getId()), $this->person->getId());
        $version = $this->refresh(new EventoVersionDefinition($this->apps->getId()), $this->version->getId());
        $registration = $this->refresh(
            new InscripcionDefinition($this->apps->getId()),
            $this->registration->getId()
        );

        $this->assertSame([$this->program->name], json_decode((string) $version->programas, true));
        $this->assertSame([$this->program->name], json_decode((string) $registration->programas, true));
    }

    public function test_a_registration_still_answers_the_columns_live_clients_select(): void
    {
        $definition = new InscripcionDefinition($this->apps->getId());
        $this->refresh(new EjecutivoDefinition($this->apps->getId()), $this->person->getId());
        $this->refresh($definition, $this->registration->getId());

        $rows = new ReportQueryService()->search(
            $definition,
            $this->apps,
            $this->company,
            select: ['inscripcion_id', 'programa', 'programa_completado', 'programas'],
            limit: 1
        );

        $this->assertArrayHasKey('programa', $rows[0]);
        $this->assertArrayHasKey('programa_completado', $rows[0]);
    }

    public function test_a_person_lists_the_programs_they_have_started(): void
    {
        $row = $this->refresh(new EjecutivoDefinition($this->apps->getId()), $this->person->getId());

        $this->assertSame([$this->program->name], json_decode((string) $row->programas, true));
    }

    public function test_saving_a_program_queues_every_row_built_from_it(): void
    {
        Queue::fake();
        $this->enableIntrasReporting();

        $this->program->name = 'Renamed track ' . uniqid();
        $this->program->saveOrFail();

        $this->assertRefreshQueued('evento_version', $this->version->getId());
        $this->assertRefreshQueued('inscripcion', $this->registration->getId());
        $this->assertRefreshQueued('programa_avance', $this->progress->getId());
        $this->assertRefreshQueued('ejecutivo', $this->person->getId());
    }

    public function test_renaming_an_event_queues_the_progress_rows_that_name_it(): void
    {
        Queue::fake();
        $this->enableIntrasReporting();

        $this->missing->name = 'Renamed event ' . uniqid();
        $this->missing->saveOrFail();

        $this->assertRefreshQueued('programa_avance', $this->progress->getId());
    }

    public function test_a_rebuild_queues_the_rows_of_the_people_it_changed(): void
    {
        $newcomer = $this->createPerson();
        $this->register($newcomer, $this->version);

        Queue::fake();
        $this->enableIntrasReporting();

        new RebuildProgramProgressAction($this->program)->execute();

        $this->assertRefreshQueued('programa_avance', $this->progressOf($this->program, $newcomer)->getId());
        $this->assertRefreshQueued('ejecutivo', $newcomer->getId());

        Queue::assertNotPushed(
            RefreshReportRowsJob::class,
            fn (RefreshReportRowsJob $job): bool => $job->model === 'programa_avance'
                && in_array((int) $this->progress->getId(), $job->ids, true)
        );
    }

    private function refresh(RefreshableReportInterface $definition, int $id): object
    {
        $schema = new ReportSchemaService();
        $schema->sync($definition, $this->apps->getId());

        $this->refreshed[] = [
            'definition' => $definition,
            'ids' => [$id],
        ];

        new ReportRefreshService()->refresh(
            $definition,
            $this->apps,
            $this->company,
            [$id]
        );

        return $schema->connection()
            ->table($schema->tableFor($definition, $this->apps->getId()))
            ->where($definition->primaryKey(), $id)
            ->first();
    }

    private function assertRefreshQueued(string $model, int $id): void
    {
        Queue::assertPushed(
            RefreshReportRowsJob::class,
            fn (RefreshReportRowsJob $job): bool => $job->model === $model && in_array($id, $job->ids, true)
        );
    }
}
