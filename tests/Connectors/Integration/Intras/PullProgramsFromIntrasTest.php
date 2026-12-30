<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Intras;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Intras\Actions\PullEventsFromIntrasAction;
use Kanvas\Connectors\Intras\Actions\PullProgramsFromIntrasAction;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Connectors\Intras\Support\LegacyIdMap;
use Kanvas\Currencies\Models\Currencies;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Event\Programs\Models\Program;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Integration\Intras\Concerns\SeedsSipgoEventGraph;
use Tests\Event\Concerns\CreatesEventVersions;
use Tests\TestCase;

/**
 * SIPGO `programs` + `programs_events` into Event programs. Serial: the Intras connection
 * settings are app settings in shared Redis.
 */
#[Group('serial')]
final class PullProgramsFromIntrasTest extends TestCase
{
    use CreatesEventVersions;
    use DatabaseTransactions;
    use SeedsSipgoEventGraph;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'event'];

    private const int PROGRAM_ID = 9001;

    protected $apps;
    protected $user;
    protected Companies $company;

    /** @var array<int, Event> keyed by SIPGO event id */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->apps = app(Apps::class);
        $this->user = static::$cachedUser;
        $this->company = $this->user->getCurrentCompany();

        $this->createSipgoSchema();
        $this->pointIntrasAtScratchDatabase();
        $this->prepareKanvasForSipgoEvents($this->apps, $this->company);

        foreach ([7001, 7002, 7003] as $legacyEventId) {
            $this->events[$legacyEventId] = $this->createEvent();
            $this->events[$legacyEventId]->set(CustomFieldEnum::INTRAS_EVENT_ID->value, $legacyEventId);
        }
    }

    protected function tearDown(): void
    {
        $this->restoreIntrasSettings();

        parent::tearDown();
    }

    public function test_a_program_lands_with_its_fields_and_its_events_in_order(): void
    {
        $this->seedProgram(eventIds: [7002, 7001]);

        $result = $this->pull();
        $program = $this->importedProgram();

        $this->assertSame(1, $result['programs']);
        $this->assertSame(2, $result['events']);
        $this->assertSame('ESPECIALIZACION EN VENTAS', $program->name);
        $this->assertSame('#aa3355', $program->color);
        $this->assertTrue($program->is_active);
        $this->assertSame(1250.0, $program->price);
        $this->assertSame(Currencies::where('code', 'DOP')->value('id'), $program->currency_id);
        $this->assertSame('2026-02-01', $program->start_date->toDateString());
        $this->assertSame('2026-11-30', $program->end_date->toDateString());
        $this->assertNull($program->required_count);
        $this->assertSame(
            [$this->events[7002]->getId(), $this->events[7001]->getId()],
            $program->events->modelKeys()
        );
    }

    public function test_a_second_run_updates_the_same_program(): void
    {
        $this->seedProgram(eventIds: [7001, 7002]);
        $this->pull();
        $firstId = $this->importedProgram()->getId();

        $this->sipgo()->table('programs')->where('id', self::PROGRAM_ID)->update([
            'name' => 'ESPECIALIZACION EN VENTAS B2B',
            'programs_statuses_id' => 3,
        ]);
        $this->sipgo()->table('programs_events')->insert([
            'programs_id' => self::PROGRAM_ID,
            'events_id' => 7003,
        ]);

        $this->pull();
        $program = $this->importedProgram();

        $this->assertSame($firstId, $program->getId());
        $this->assertSame('ESPECIALIZACION EN VENTAS B2B', $program->name);
        $this->assertFalse($program->is_active);
        $this->assertCount(3, $program->events);
        $this->assertCount(1, $this->importedProgramIds());
    }

    public function test_a_deleted_link_and_an_event_kanvas_does_not_have_are_left_out(): void
    {
        $this->seedProgram(eventIds: [7001, 7002, 7999]);
        $this->sipgo()->table('programs_events')->where('events_id', 7002)->update(['is_deleted' => 1]);

        $this->pull();

        $this->assertSame([$this->events[7001]->getId()], $this->importedProgram()->events->modelKeys());
    }

    public function test_a_program_sipgo_took_every_event_off_is_emptied(): void
    {
        $this->seedProgram(eventIds: [7001, 7002]);
        // A second program keeps the link table from reading as a broken, empty feed.
        $this->seedProgram(eventIds: [7003], id: self::PROGRAM_ID + 1, name: 'CERTIFICADO EN LIDERAZGO');
        $this->pull();

        $this->sipgo()
            ->table('programs_events')
            ->where('programs_id', self::PROGRAM_ID)
            ->update(['is_deleted' => 1]);
        $this->pull();

        $this->assertSame([], $this->importedProgram()->events->modelKeys());
    }

    public function test_a_program_whose_events_kanvas_lacks_keeps_its_events(): void
    {
        $this->seedProgram(eventIds: [7001]);
        $this->pull();

        // SIPGO still links it, to an event this company's map no longer resolves.
        $this->sipgo()->table('programs_events')->where('events_id', 7001)->update(['events_id' => 7999]);
        $this->pull();

        $this->assertSame([$this->events[7001]->getId()], $this->importedProgram()->events->modelKeys());
    }

    public function test_the_required_count_set_in_kanvas_survives_a_reimport(): void
    {
        $this->seedProgram(eventIds: [7001, 7002, 7003]);
        $this->pull();

        $program = $this->importedProgram();
        $program->required_count = 2;
        $program->saveOrFail();

        $this->pull();

        $this->assertSame(2, $this->importedProgram()->required_count);
    }

    public function test_a_program_deleted_in_sipgo_is_removed_and_comes_back_when_restored(): void
    {
        $this->seedProgram(eventIds: [7001]);
        // A second live program, so the read is not the empty one that removes nothing.
        $this->seedProgram(eventIds: [7002], id: self::PROGRAM_ID + 1, name: 'CERTIFICADO EN LIDERAZGO');
        $this->pull();
        $programId = $this->importedProgram()->getId();

        $this->sipgo()->table('programs')->where('id', self::PROGRAM_ID)->update(['is_deleted' => 1]);
        $result = $this->pull();

        $this->assertSame(1, $result['removed']);
        $this->assertNull(Program::query()->where('id', $programId)->first());

        $this->sipgo()->table('programs')->where('id', self::PROGRAM_ID)->update(['is_deleted' => 0]);
        $this->pull();

        $this->assertSame($programId, $this->importedProgram()->getId());
    }

    public function test_a_program_with_none_of_this_companys_events_is_not_imported(): void
    {
        $this->seedProgram(eventIds: [7999]);

        $this->assertSame(0, $this->pull()['programs']);
        $this->assertSame([], $this->importedProgramIds());
    }

    public function test_an_empty_read_removes_nothing(): void
    {
        $this->seedProgram(eventIds: [7001]);
        $this->pull();

        $this->sipgo()->table('programs')->delete();
        $result = $this->pull();

        $this->assertSame(0, $result['removed']);
        $this->assertFalse($this->importedProgram()->trashed());
    }

    /**
     * The platform tells a cancelled status by slug; SIPGO's is only named, in Spanish.
     */
    public function test_the_event_import_marks_sipgos_cancelled_version_status(): void
    {
        $this->seedSipgoVersion(8101, []);

        new PullEventsFromIntrasAction(
            $this->apps,
            $this->company,
            $this->user,
            agencyId: self::AGENCY_ID,
        )->execute();

        $cancelled = EventStatus::fromApp($this->apps)
            ->fromCompany($this->company)
            ->where('name', 'Cancelado')
            ->firstOrFail();

        $this->assertSame(strtolower(EventStatusEnum::CANCELLED->value), $cancelled->slug);
    }

    /**
     * @param array<int, int> $eventIds SIPGO event ids, in order
     */
    private function seedProgram(
        array $eventIds,
        int $id = self::PROGRAM_ID,
        string $name = 'ESPECIALIZACION EN VENTAS'
    ): void {
        $this->sipgo()->table('programs')->insert([
            'id' => $id,
            'name' => $name,
            'color' => '#aa3355',
            'programs_statuses_id' => 2,
            'currencies_id' => 2,
            'price' => 1250,
            'start_date' => '2026-02-01',
            'end_date' => '2026-11-30',
            'created_at' => '2025-12-01 09:00:00',
        ]);

        foreach ($eventIds as $eventId) {
            $this->sipgo()->table('programs_events')->insert([
                'programs_id' => $id,
                'events_id' => $eventId,
            ]);
        }
    }

    /**
     * @return array{programs: int, events: int, removed: int}
     */
    private function pull(): array
    {
        return new PullProgramsFromIntrasAction($this->apps, $this->company, $this->user)->execute();
    }

    private function importedProgram(): Program
    {
        return $this->tenantPrograms()
            ->where('id', $this->importedProgramIds()[self::PROGRAM_ID] ?? 0)
            ->firstOrFail();
    }

    /**
     * @return array<int, int> SIPGO id => Kanvas id
     */
    private function importedProgramIds(): array
    {
        return LegacyIdMap::load(Program::class, CustomFieldEnum::INTRAS_PROGRAM_ID, $this->company);
    }

    private function tenantPrograms()
    {
        return Program::query()->fromApp($this->apps)->fromCompany($this->company);
    }
}
