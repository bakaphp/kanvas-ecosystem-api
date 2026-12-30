<?php

declare(strict_types=1);

namespace Tests\GraphQL\Event;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Participants\Models\ParticipantType;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Support\Setup;
use Tests\Event\Concerns\BuildsEventPrograms;
use Tests\TestCase;

class EventProgramCrudTest extends TestCase
{
    use BuildsEventPrograms;
    use DatabaseTransactions;

    protected $apps;
    protected $user;
    protected $company;

    private const string CREATE = '
        mutation($input: EventProgramInput!) {
            createEventProgram(input: $input) {
                id
                name
                slug
                is_active
                required_count
                events_required
                price
                start_date
                events { id }
            }
        }
    ';

    private const string UPDATE = '
        mutation($id: ID!, $input: EventProgramUpdateInput!) {
            updateEventProgram(id: $id, input: $input) {
                id
                name
                is_active
                required_count
                events_required
                events { id }
            }
        }
    ';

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
    }

    public function testCreateKeepsTheEventsInTheOrderGiven(): void
    {
        $first = $this->createEvent();
        $second = $this->createEvent();
        $name = 'Sales specialization ' . uniqid();

        $response = $this->graphQL(self::CREATE, [
            'input' => [
                'name' => $name,
                'color' => '#1f6feb',
                'price' => 1500.5,
                'start_date' => '2027-01-15',
                'event_ids' => [$second->getId(), $first->getId()],
            ],
        ])->assertSuccessful();

        $response->assertJson([
            'data' => [
                'createEventProgram' => [
                    'name' => $name,
                    'is_active' => true,
                    'required_count' => null,
                    'events_required' => 2,
                    'price' => 1500.5,
                    'start_date' => '2027-01-15',
                    'events' => [
                        ['id' => (string) $second->getId()],
                        ['id' => (string) $first->getId()],
                    ],
                ],
            ],
        ]);
    }

    public function testUpdateOverlaysOnlyWhatWasSent(): void
    {
        $events = [$this->createEvent(), $this->createEvent(), $this->createEvent()];
        $program = $this->createProgram($events);

        $this->graphQL(self::UPDATE, [
            'id' => $program->getId(),
            'input' => [
                'required_count' => 2,
                'is_active' => false,
            ],
        ])->assertSuccessful()->assertJson([
            'data' => [
                'updateEventProgram' => [
                    'name' => $program->name,
                    'is_active' => false,
                    'required_count' => 2,
                    'events_required' => 2,
                    'events' => array_map(
                        fn (Event $event): array => ['id' => (string) $event->getId()],
                        $events
                    ),
                ],
            ],
        ]);

        $this->graphQL(self::UPDATE, [
            'id' => $program->getId(),
            'input' => [
                'required_count' => null,
                'event_ids' => [$events[2]->getId()],
            ],
        ])->assertSuccessful()->assertJson([
            'data' => [
                'updateEventProgram' => [
                    'required_count' => null,
                    'events_required' => 1,
                    'events' => [['id' => (string) $events[2]->getId()]],
                ],
            ],
        ]);
    }

    public function testRequiredCountCannotExceedTheProgramsEvents(): void
    {
        $response = $this->graphQL(self::CREATE, [
            'input' => [
                'name' => 'Too demanding ' . uniqid(),
                'required_count' => 3,
                'event_ids' => [$this->createEvent()->getId()],
            ],
        ]);

        $this->assertStringContainsString('required_count', (string) $response->json('errors.0.message'));
    }

    public function testAProgramThatLostAnEventCanStillBeRenamed(): void
    {
        $events = [$this->createEvent(), $this->createEvent()];
        $program = $this->createProgram($events);
        $program->required_count = 2;
        $program->saveOrFail();
        $events[1]->delete();
        $name = 'Renamed ' . uniqid();

        $this->graphQL(self::UPDATE, [
            'id' => $program->getId(),
            'input' => ['name' => $name],
        ])->assertSuccessful()->assertJson([
            'data' => [
                'updateEventProgram' => [
                    'name' => $name,
                    'required_count' => 2,
                    'events_required' => 1,
                ],
            ],
        ]);
    }

    public function testAnEventOfAnotherCompanyCannotBeAdded(): void
    {
        $foreign = $this->createEvent();
        Event::query()
            ->where('id', $foreign->getId())
            ->update(['companies_id' => $this->company->getId() + 987654]);

        $response = $this->graphQL(self::CREATE, [
            'input' => [
                'name' => 'Cross tenant ' . uniqid(),
                'event_ids' => [$foreign->getId()],
            ],
        ]);

        $this->assertStringContainsString('Events not found', (string) $response->json('errors.0.message'));
    }

    public function testAnAppKeyDoesNotLetAnotherCompanysEventIn(): void
    {
        $foreign = $this->createEvent();
        Event::query()
            ->where('id', $foreign->getId())
            ->update(['companies_id' => $this->company->getId() + 987654]);

        $response = $this->graphQL(
            self::CREATE,
            [
                'input' => [
                    'name' => 'Cross tenant ' . uniqid(),
                    'event_ids' => [$foreign->getId()],
                ],
            ],
            [],
            [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $this->apps->keys()->first()->client_secret_id]
        );

        $this->assertStringContainsString('Events not found', (string) $response->json('errors.0.message'));
    }

    public function testDeleteRemovesItFromTheList(): void
    {
        $program = $this->createProgram([$this->createEvent()]);

        $this->graphQL('mutation($id: ID!) { deleteEventProgram(id: $id) }', ['id' => $program->getId()])
            ->assertSuccessful()
            ->assertJson(['data' => ['deleteEventProgram' => true]]);

        $listed = $this->graphQL('
            query($where: QueryEventProgramsWhereWhereConditions) {
                eventPrograms(where: $where) { data { id } }
            }
        ', [
            'where' => [
                'column' => 'ID',
                'operator' => 'EQ',
                'value' => $program->getId(),
            ],
        ])->assertSuccessful();

        $this->assertSame([], $listed->json('data.eventPrograms.data'));
        $this->assertNull(Program::query()->where('id', $program->getId())->first());
    }

    public function testAProgramOfAnotherCompanyIsNotListedOrEditable(): void
    {
        $program = $this->createProgram([$this->createEvent()]);
        Program::query()
            ->where('id', $program->getId())
            ->update(['companies_id' => $this->company->getId() + 987654]);

        $listed = $this->graphQL('
            query($where: QueryEventProgramsWhereWhereConditions) {
                eventPrograms(where: $where) { data { id } }
            }
        ', [
            'where' => [
                'column' => 'ID',
                'operator' => 'EQ',
                'value' => $program->getId(),
            ],
        ])->assertSuccessful();

        $this->assertSame([], $listed->json('data.eventPrograms.data'));

        $update = $this->graphQL(self::UPDATE, [
            'id' => $program->getId(),
            'input' => ['name' => 'Hijacked'],
        ]);

        $this->assertNotNull($update->json('errors'));
    }

    public function testAnEventListsItsProgramsAndAPersonTheirProgress(): void
    {
        $taken = $this->createEvent();
        $missing = $this->createEvent();
        $program = $this->createProgram([$taken, $missing]);
        $person = $this->createPerson();

        // Loudly, so the row is there because the registration put it there.
        $this->newRegistration(
            $this->createParticipant($person),
            $this->versionEndingOn($taken, Carbon::now()->subMonth())
        )->saveOrFail();

        $this->graphQL('
            query($where: QueryEventsWhereWhereConditions) {
                events(where: $where) { data { id programs { id name } } }
            }
        ', [
            'where' => [
                'column' => 'ID',
                'operator' => 'EQ',
                'value' => $taken->getId(),
            ],
        ])
            ->assertSuccessful()
            ->assertJsonPath('data.events.data.0.programs.0.id', (string) $program->getId());

        $progress = $this->graphQL('
            query($where: QueryEventProgramProgressWhereWhereConditions) {
                eventProgramProgress(where: $where) {
                    data {
                        program { id }
                        people { id }
                        registered_count
                        required_count
                        pending_count
                        completes_on
                        is_completed
                        taken_events { id }
                        pending_events { id }
                    }
                }
            }
        ', [
            'where' => [
                'column' => 'PEOPLE_ID',
                'operator' => 'EQ',
                'value' => $person->getId(),
            ],
        ])->assertSuccessful();

        $progress->assertJson([
            'data' => [
                'eventProgramProgress' => [
                    'data' => [
                        [
                            'program' => ['id' => (string) $program->getId()],
                            'people' => ['id' => (string) $person->getId()],
                            'registered_count' => 1,
                            'required_count' => 2,
                            'pending_count' => 1,
                            'completes_on' => null,
                            'is_completed' => false,
                            'taken_events' => [['id' => (string) $taken->getId()]],
                            'pending_events' => [['id' => (string) $missing->getId()]],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame(1, $person->programProgress()->count());
    }

    public function testANewParticipantTypeCountsUnlessToldOtherwise(): void
    {
        $this->graphQL('
            mutation($input: EventLookupInput!) {
                createParticipantType(input: $input) { id counts_as_attendance }
            }
        ', ['input' => ['name' => 'Attendee ' . uniqid()]])
            ->assertSuccessful()
            ->assertJson(['data' => ['createParticipantType' => ['counts_as_attendance' => true]]]);
    }

    public function testAParticipantTypeCanBeMarkedAsNotCounting(): void
    {
        $created = $this->graphQL('
            mutation($input: EventLookupInput!) {
                createParticipantType(input: $input) { id counts_as_attendance }
            }
        ', [
            'input' => [
                'name' => 'Interested ' . uniqid(),
                'counts_as_attendance' => false,
            ],
        ])->assertSuccessful();

        $this->assertFalse($created->json('data.createParticipantType.counts_as_attendance'));

        $id = (int) $created->json('data.createParticipantType.id');

        $this->graphQL('
            mutation($id: ID!, $input: EventLookupUpdateInput!) {
                updateParticipantType(id: $id, input: $input) { counts_as_attendance }
            }
        ', [
            'id' => $id,
            'input' => ['counts_as_attendance' => true],
        ])
            ->assertSuccessful()
            ->assertJson(['data' => ['updateParticipantType' => ['counts_as_attendance' => true]]]);

        $this->assertTrue(ParticipantType::query()->where('id', $id)->firstOrFail()->counts_as_attendance);
    }
}
