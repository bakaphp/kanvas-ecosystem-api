<?php

declare(strict_types=1);

namespace Tests\Event\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Kanvas\Analytics\Reporting\Support\ReportRefreshSuppressor;
use Kanvas\Apps\Models\Apps;
use Kanvas\Event\Events\Enums\EventStatusEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventStatus;
use Kanvas\Event\Programs\Actions\RebuildProgramProgressAction;
use Kanvas\Event\Programs\Jobs\RebuildProgramProgressJob;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Models\ProgramProgress;
use Kanvas\Event\Support\Setup;
use Kanvas\Guild\Customers\Actions\MergePeopleAction;
use Tests\Event\Concerns\BuildsEventPrograms;
use Tests\TestCase;

class ProgramProgressTest extends TestCase
{
    use BuildsEventPrograms;
    use DatabaseTransactions;

    protected $apps;
    protected $user;
    protected $company;

    /** @var array<int, Event> */
    private array $events;
    private Program $program;

    protected function connectionsToTransact(): array
    {
        return [null, 'event', 'crm'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->apps = app(Apps::class);
        $this->user = Auth::user();
        $this->company = $this->user->getCurrentCompany();

        new Setup($this->apps, $this->user, $this->company)->run();

        $this->events = [$this->createEvent(), $this->createEvent(), $this->createEvent()];
        $this->program = $this->createProgram($this->events);
    }

    public function test_a_person_with_no_event_of_the_program_has_no_progress(): void
    {
        $person = $this->createPerson();
        $this->register($person, $this->versionEndingOn($this->createEvent(), Carbon::now()->subMonth()));

        $this->rebuild();

        $this->assertNull($this->progressOf($this->program, $person));
    }

    public function test_some_of_the_events_leaves_the_rest_pending(): void
    {
        $person = $this->createPerson();
        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()));

        $this->rebuild();

        $progress = $this->progressOf($this->program, $person);

        $this->assertSame(1, $progress->registered_count);
        $this->assertSame(3, $progress->requiredCount());
        $this->assertSame(2, $progress->pendingCount());
        $this->assertNull($progress->completes_on);
        $this->assertFalse($progress->isCompleted());
        $this->assertSame([$this->events[0]->getId()], $progress->takenEvents()->modelKeys());
        $this->assertSame(
            [$this->events[1]->getId(), $this->events[2]->getId()],
            $progress->pendingEvents()->modelKeys()
        );
    }

    public function test_every_event_taken_completes_the_program_on_the_last_one(): void
    {
        $person = $this->createPerson();
        $lastDay = Carbon::now()->subDays(5);

        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonths(3)));
        $this->register($person, $this->versionEndingOn($this->events[1], Carbon::now()->subMonths(2)));
        $this->register($person, $this->versionEndingOn($this->events[2], $lastDay));

        $this->rebuild();

        $progress = $this->progressOf($this->program, $person);

        $this->assertSame(3, $progress->registered_count);
        $this->assertSame(0, $progress->pendingCount());
        $this->assertSame($lastDay->toDateString(), $progress->completes_on->toDateString());
        $this->assertTrue($progress->isCompleted());
    }

    public function test_an_event_still_ahead_counts_as_registered_but_does_not_complete_yet(): void
    {
        $person = $this->createPerson();
        $upcoming = Carbon::now()->addMonth();

        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonths(3)));
        $this->register($person, $this->versionEndingOn($this->events[1], Carbon::now()->subMonths(2)));
        $this->register($person, $this->versionEndingOn($this->events[2], $upcoming));

        $this->rebuild();

        $progress = $this->progressOf($this->program, $person);

        $this->assertSame(0, $progress->pendingCount());
        $this->assertSame($upcoming->toDateString(), $progress->completes_on->toDateString());
        $this->assertFalse($progress->isCompleted());
        $this->assertSame([$this->events[2]->getId()], $progress->scheduledEvents()->modelKeys());
        $this->assertCount(2, $progress->takenEvents());
    }

    public function test_a_registration_type_that_does_not_count_earns_nothing_until_it_does(): void
    {
        $person = $this->createPerson();
        $interested = $this->createParticipantType(countsAsAttendance: false);

        $lastMonth = $this->versionEndingOn($this->events[0], Carbon::now()->subMonth());
        $this->register($person, $lastMonth, $interested);
        $this->rebuild();

        $this->assertNull($this->progressOf($this->program, $person));

        // Through the observer: turning the flag on has to reach every program of the company.
        $interested->counts_as_attendance = true;
        $interested->saveOrFail();

        $this->assertSame(1, $this->progressOf($this->program, $person)->registered_count);
    }

    public function test_a_cancelled_version_does_not_count(): void
    {
        $person = $this->createPerson();
        $version = $this->versionEndingOn($this->events[0], Carbon::now()->subMonth());
        $this->register($person, $version);
        $this->rebuild();
        $this->assertSame(1, $this->progressOf($this->program, $person)->registered_count);

        $cancelled = EventStatus::create([
            'apps_id' => $this->apps->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            // Named the way a Spanish-speaking tenant does: the slug is what marks it.
            'name' => 'Cancelado ' . uniqid(),
            'slug' => strtolower(EventStatusEnum::CANCELLED->value),
        ]);

        $version->event_status_id = $cancelled->getId();
        $version->saveOrFail();

        $this->assertNull($this->progressOf($this->program, $person));
    }

    public function test_two_editions_of_one_event_count_once(): void
    {
        $person = $this->createPerson();
        $first = Carbon::now()->subMonths(6);

        $this->register($person, $this->versionEndingOn($this->events[0], $first));
        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()));

        $this->rebuild();

        $this->assertSame(1, $this->progressOf($this->program, $person)->registered_count);
    }

    public function test_an_event_shared_by_two_programs_counts_in_both(): void
    {
        $other = $this->createProgram([$this->events[0], $this->createEvent()]);
        $person = $this->createPerson();

        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()));

        $this->rebuild();
        new RebuildProgramProgressAction($other)->execute();

        $this->assertSame(1, $this->progressOf($this->program, $person)->registered_count);
        $this->assertSame(1, $this->progressOf($other, $person)->registered_count);
        $this->assertSame(2, $person->programProgress()->count());
    }

    public function test_a_program_that_needs_two_of_three_completes_on_the_second(): void
    {
        $program = $this->createProgram($this->events, requiredCount: 2);
        $person = $this->createPerson();
        $second = Carbon::now()->subMonth();

        $this->register($person, $this->versionEndingOn($this->events[2], Carbon::now()->subMonths(4)));
        $this->register($person, $this->versionEndingOn($this->events[0], $second));

        new RebuildProgramProgressAction($program)->execute();

        $progress = $this->progressOf($program, $person);

        $this->assertSame(2, $progress->requiredCount());
        $this->assertSame(0, $progress->pendingCount());
        $this->assertSame($second->toDateString(), $progress->completes_on->toDateString());
        $this->assertTrue($progress->isCompleted());
    }

    public function test_a_merged_person_has_one_row_with_both_histories(): void
    {
        $survivor = $this->createPerson();
        $duplicate = $this->createPerson();

        $this->register($survivor, $this->versionEndingOn($this->events[0], Carbon::now()->subMonths(2)));
        $this->register($duplicate, $this->versionEndingOn($this->events[1], Carbon::now()->subMonth()));
        $this->rebuild();

        new MergePeopleAction($duplicate, $survivor, $this->user)->execute();

        $this->assertSame(2, $this->progressOf($this->program, $survivor)->registered_count);
        $this->assertNull($this->progressOf($this->program, $duplicate));
    }

    public function test_dropping_out_flags_the_row_and_coming_back_revives_it(): void
    {
        $person = $this->createPerson();
        $registration = $this->register(
            $person,
            $this->versionEndingOn($this->events[0], Carbon::now()->subMonth())
        );
        $this->rebuild();

        $rowId = $this->progressOf($this->program, $person)->getId();

        $registration->is_deleted = true;
        $registration->saveQuietly();
        $this->rebuild();

        $this->assertNull($this->progressOf($this->program, $person));
        $this->assertTrue(ProgramProgress::withTrashed()->where('id', $rowId)->firstOrFail()->trashed());

        $registration->is_deleted = false;
        $registration->saveQuietly();
        $this->rebuild();

        $this->assertSame($rowId, $this->progressOf($this->program, $person)->getId());
    }

    public function test_rebuilding_twice_changes_nothing(): void
    {
        $lastMonth = $this->versionEndingOn($this->events[0], Carbon::now()->subMonth());
        $this->register($this->createPerson(), $lastMonth);

        $this->assertSame(1, $this->rebuild());
        $this->assertSame(0, $this->rebuild());
    }

    public function test_deleting_a_program_takes_its_progress_with_it(): void
    {
        $person = $this->createPerson();
        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()));
        $this->rebuild();

        $this->program->delete();

        $this->assertNull($this->progressOf($this->program, $person));
    }

    public function test_a_rebuild_queued_before_the_program_was_deleted_revives_nothing(): void
    {
        $person = $this->createPerson();
        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()));
        $this->rebuild();

        $this->program->delete();

        $this->assertSame(0, $this->rebuild());
        $this->assertNull($this->progressOf($this->program, $person));
    }

    public function test_renaming_a_status_to_cancelled_requeues_the_companys_programs(): void
    {
        $status = EventStatus::create([
            'apps_id' => $this->apps->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            'name' => 'Postponed ' . uniqid(),
        ]);

        Queue::fake();

        $status->name = EventStatusEnum::CANCELLED->value;
        $status->saveOrFail();

        Queue::assertPushed(
            RebuildProgramProgressJob::class,
            fn (RebuildProgramProgressJob $job): bool => $job->program->is($this->program)
        );
    }

    public function test_a_registration_queues_only_the_programs_its_event_is_in(): void
    {
        $person = $this->createPerson();
        $inProgram = $this->versionEndingOn($this->events[0], Carbon::now()->subMonth());
        $outside = $this->versionEndingOn($this->createEvent(), Carbon::now()->subMonth());

        Queue::fake();

        $this->newRegistration($this->createParticipant($person), $outside)->saveOrFail();
        Queue::assertNotPushed(RebuildProgramProgressJob::class);

        $this->newRegistration($this->createParticipant($person), $inProgram)->saveOrFail();
        Queue::assertPushed(
            RebuildProgramProgressJob::class,
            fn (RebuildProgramProgressJob $job): bool => $job->program->is($this->program)
        );
    }

    public function test_a_registration_saved_in_a_transaction_queues_once_it_commits(): void
    {
        $registration = $this->newRegistration(
            $this->createParticipant($this->createPerson()),
            $this->versionEndingOn($this->events[0], Carbon::now()->subMonth())
        );

        Queue::fake();

        DB::connection('event')->transaction(function () use ($registration): void {
            $registration->saveOrFail();

            Queue::assertNotPushed(RebuildProgramProgressJob::class);
        });

        Queue::assertPushed(
            RebuildProgramProgressJob::class,
            fn (RebuildProgramProgressJob $job): bool => $job->program->is($this->program)
        );
    }

    public function test_a_bulk_path_that_suppressed_report_refresh_queues_nothing(): void
    {
        $person = $this->createPerson();
        $version = $this->versionEndingOn($this->events[0], Carbon::now()->subMonth());

        Queue::fake();

        ReportRefreshSuppressor::while(
            fn () => $this->newRegistration($this->createParticipant($person), $version)->saveOrFail()
        );

        Queue::assertNotPushed(RebuildProgramProgressJob::class);
    }

    public function test_moving_a_version_date_requeues_its_programs(): void
    {
        $version = $this->versionEndingOn($this->events[0], Carbon::now()->addMonth());

        Queue::fake();

        $version->end_at = Carbon::now()->addMonths(2);
        $version->saveOrFail();

        Queue::assertPushed(RebuildProgramProgressJob::class, 1);
    }

    public function test_moving_a_registration_off_the_program_requeues_the_program_it_left(): void
    {
        $registration = $this->register(
            $this->createPerson(),
            $this->versionEndingOn($this->events[0], Carbon::now()->subMonth())
        );
        $outside = $this->versionEndingOn($this->createEvent(), Carbon::now()->subMonth());

        Queue::fake();

        $registration->event_version_id = $outside->getId();
        $registration->saveOrFail();

        Queue::assertPushed(
            RebuildProgramProgressJob::class,
            fn (RebuildProgramProgressJob $job): bool => $job->program->is($this->program)
        );
    }

    public function test_moving_a_registration_onto_the_program_queues_it_with_the_old_version_loaded(): void
    {
        $registration = $this->register(
            $this->createPerson(),
            $this->versionEndingOn($this->createEvent(), Carbon::now()->subMonth())
        );
        $registration->load('eventVersion');
        $inside = $this->versionEndingOn($this->events[0], Carbon::now()->subMonth());

        Queue::fake();

        $registration->event_version_id = $inside->getId();
        $registration->saveOrFail();

        Queue::assertPushed(
            RebuildProgramProgressJob::class,
            fn (RebuildProgramProgressJob $job): bool => $job->program->is($this->program)
        );
    }

    public function test_moving_a_participant_to_another_person_requeues_its_programs(): void
    {
        $participant = $this->createParticipant($this->createPerson());
        $this->register(
            $this->createPerson(),
            $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()),
            participant: $participant
        );

        Queue::fake();

        $participant->people_id = $this->createPerson()->getId();
        $participant->saveOrFail();

        Queue::assertPushed(
            RebuildProgramProgressJob::class,
            fn (RebuildProgramProgressJob $job): bool => $job->program->is($this->program)
        );
    }

    public function test_the_command_rebuilds_the_apps_programs(): void
    {
        $person = $this->createPerson();
        $this->register($person, $this->versionEndingOn($this->events[0], Carbon::now()->subMonth()));

        $this->artisan('kanvas:events:rebuild-program-progress', ['app_id' => $this->apps->getId()])
            ->assertSuccessful();

        $this->assertSame(1, $this->progressOf($this->program, $person)->registered_count);
    }

    private function rebuild(): int
    {
        return new RebuildProgramProgressAction($this->program)->execute();
    }
}
