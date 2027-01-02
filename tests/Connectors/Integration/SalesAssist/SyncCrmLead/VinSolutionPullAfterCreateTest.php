<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssist\SyncCrmLead;

use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\SyncCrmLeadAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSyncResult;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Actions\PullLeadAction;
use Kanvas\Connectors\VinSolution\Client;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Jobs\PullLeadCreatedFromPageJob;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Guild\Leads\Models\LeadSource;
use Kanvas\Intelligence\Agents\Actions\Outreach\ReachOutToNewLeadAction;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Kanvas\Workflow\Rules\Models\Rule;
use Mockery;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;
use Tests\Intelligence\Agents\Outreach\Concerns\RunsHeldFirstMessages;
use Tests\TestCase;
use Tests\Workflow\Support\WatchesWorkflowEvents;

/**
 * The page creates the lead, then the VinSolutions pull runs for the same id, with its API client faked.
 *
 * Separate processes: the client is built inline, so it can only be replaced before its class is loaded.
 * `crm` and `ecosystem` are not wrapped in a transaction: the pull finds the lead by joining one from the
 * other, and would not see what the page sync wrote. The rows are deleted instead.
 */
#[Group('serial')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VinSolutionPullAfterCreateTest extends TestCase
{
    use DatabaseTransactions;
    use RunsHeldFirstMessages;
    use WatchesWorkflowEvents;

    private const int VIN_USER_ID = 777;

    protected $connectionsToTransact = [null, 'workflow', 'social', 'intelligence'];

    private Rule $created;
    private Rule $aiTrigger;
    private mixed $previousDealer = null;
    private mixed $previousVinUser = null;
    private ?int $createdWhenVehicleWasRead = null;
    private bool $vinSolutionsIsDown = false;
    private string $clientId;
    private string $leadId;
    private string $sourceId;
    private string $sourceName;
    private string $leadCreatedAt;
    private int $typeId = 9;
    private string $coBuyerId;
    private bool $hasDetails = false;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake([PullLeadCreatedFromPageJob::class]);
        $this->leadCreatedAt = now('UTC')->toIso8601String();

        $this->clientId = (string) random_int(100000000, 999999999);
        $this->leadId = (string) random_int(100000000, 999999999);
        $this->coBuyerId = (string) random_int(100000000, 999999999);
        $this->sourceId = (string) random_int(100000, 999999);
        $this->sourceName = 'Source ' . uniqid();

        $this->previousDealer = $this->company()->get(CustomFieldEnum::COMPANY->value);
        $this->company()->set(CustomFieldEnum::COMPANY->value, '1');
        $this->previousVinUser = auth()->user()->get($this->userKey());
        auth()->user()->set($this->userKey(), self::VIN_USER_ID);
        Cache::store('redis')->forget($this->leadTypesCacheKey());

        $this->created = $this->watchWorkflowEvent(WorkflowEnum::CREATED->value, Lead::class);
        $this->aiTrigger = $this->watchWorkflowEvent(WorkflowEnum::TRIGGER_AI->value, Lead::class);

        $this->fakeClient();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->leads()->each(fn (Lead $lead) => $lead->softDelete());
        $this->people()->each(fn (People $people) => $people->softDelete());
        $this->people($this->coBuyerId)->each(fn (People $people) => $people->softDelete());
        $this->sources()->delete();

        $key = CustomFieldEnum::COMPANY->value;
        $this->previousDealer === null
            ? $this->company()->del($key)
            : $this->company()->set($key, $this->previousDealer);
        $this->previousVinUser === null
            ? auth()->user()->del($this->userKey())
            : auth()->user()->set($this->userKey(), $this->previousVinUser);
        Cache::store('redis')->forget($this->leadTypesCacheKey());

        parent::tearDown();
    }

    public function testACreatedLeadFiresCreatedOnce(): void
    {
        $lead = $this->createFromPage();

        $this->assertCount(0, $this->firedWith($this->created), 'the vehicle is not read yet');
        $this->assertCount(0, $this->firedWith($this->aiTrigger));

        $this->pull();

        $this->assertSame(0, $this->createdWhenVehicleWasRead);
        $this->assertCount(1, $this->firedWith($this->created));
        $trigger = $this->firedWith($this->aiTrigger)->sole();
        $this->assertSame(TriggersEnum::NEW_LEAD->value, $trigger['trigger_type']);
        $this->assertTrue($trigger[Lead::REACH_OUT_APPLIES_MODE] ?? false);

        $this->pull();

        $this->assertCount(1, $this->firedWith($this->created));
        $this->assertCount(1, $this->firedWith($this->aiTrigger));
        $this->assertNull($lead->get(LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value));
    }

    public function testALeadWhoseFirstPullsFailIsAnnouncedOnceByTheOneThatWorks(): void
    {
        $lead = $this->createFromPage();

        $this->vinSolutionsIsDown = true;

        try {
            $this->pull();
            $this->fail('the pull should have failed');
        } catch (RuntimeException $e) {
            $this->assertSame('VinSolutions is down', $e->getMessage());
        }
        $this->vinSolutionsIsDown = false;

        DB::beginTransaction();
        $this->pull();
        DB::rollBack();

        $this->assertCount(0, $this->firedWith($this->created));
        $this->assertCount(0, $this->firedWith($this->aiTrigger));
        $this->assertNotEmpty($lead->get(LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value));

        $this->pull();
        $this->pull();

        $this->assertCount(1, $this->firedWith($this->created));
        $this->assertCount(1, $this->firedWith($this->aiTrigger));
    }

    public function testThePullAfterwardsUpdatesTheSameLead(): void
    {
        $lead = $this->createFromPage();

        $pulled = $this->pull();

        $this->assertSame($lead->getId(), (int) $pulled[0]['id']);
        $this->assertCount(1, $this->leads());
        $this->assertCount(1, $this->people());
        $this->assertSame(1, $this->sources()->count());

        $updated = Lead::getById($lead->getId());
        $this->assertSame((int) $lead->leads_types_id, (int) $updated->leads_types_id);
        $this->assertSame((int) $lead->leads_sources_id, (int) $updated->leads_sources_id);
        $this->assertSame((int) $lead->leads_status_id, (int) $updated->leads_status_id);
        $this->assertSame((int) $lead->people_id, (int) $updated->people_id);
        $this->assertNotEmpty($updated->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value));
    }

    public function testALeadWeAlreadyWroteToIsNotAnnounced(): void
    {
        $lead = $this->createFromPage();
        $lead->markFirstAnswered(new FirstAnswer(messageId: 1, userId: (int) auth()->user()->getId()));

        $this->pull();

        $this->assertCount(0, $this->firedWith($this->created));
        $this->assertCount(0, $this->firedWith($this->aiTrigger));
        $this->assertNull($lead->get(LeadCustomFieldEnum::ANNOUNCE_ON_PULL->value));
    }

    public function testALeadTheRepLeftIsPulledHeldAndSentOnceWithItsVehicle(): void
    {
        $lead = $this->createFromPage();
        $job = Queue::pushed(PullLeadCreatedFromPageJob::class)->sole();
        $this->assertTrue($job->lead->is($lead));
        $this->assertTrue($job->delay->isFuture(), 'the extension gets to pull first');

        $job->handle();
        $job->handle();

        $this->assertCount(1, $this->firedWith($this->created));
        $this->assertCount(1, $this->firedWith($this->aiTrigger));
        $lead = Lead::getById($lead->getId());
        $this->assertNotEmpty($lead->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value));

        $lead->company->set(IntelligenceConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());
        $lead->set('ai_mode', IntelligenceModeEnum::FULL_ON->value);
        $agent = $this->emailAgent($lead);
        $result = new ReachOutToNewLeadAction($lead, $agent)->execute();

        $this->assertSame(AgentReachOutConfigEnum::STATUS_SCHEDULED, $result['status']);
        $held = Message::getById($result['message_ids_scheduled'][0], app(Apps::class));
        $this->assertFalse($held->isPublic());

        $this->runDueMessage($lead, $held);

        $this->assertTrue($held->refresh()->isPublic());
        $this->assertFalse($held->isLocked());
    }

    public function testAContactWorkflowThatFailsDoesNotLeaveTheLeadUnannounced(): void
    {
        $this->watchWorkflowEvent(WorkflowEnum::CONTACT_SAVED->value, Contact::class);
        $failed = false;
        StoredWorkflow::creating(function () use (&$failed): void {
            if (! $failed) {
                $failed = true;

                throw new RuntimeException('the workflow engine is down');
            }
        });

        $this->createFromPage();
        $this->assertTrue($failed);

        $this->pull();

        $this->assertCount(1, $this->firedWith($this->created));
        Queue::assertPushed(PullLeadCreatedFromPageJob::class, 1);
    }

    public function testAnAiTriggerThatFailsDoesNotFireCreatedAgain(): void
    {
        $this->createFromPage();
        $failed = false;
        StoredWorkflow::updating(function (StoredWorkflow $workflow) use (&$failed): void {
            if (isset($workflow->workflowArguments()[3]['trigger_type'])) {
                $failed = true;

                throw new RuntimeException('the workflow engine is down');
            }
        });

        $this->pull();
        $this->pull();

        $this->assertTrue($failed);
        $this->assertCount(1, $this->firedWith($this->created));
    }

    public function testASourceWithTheSameNameAndAnotherIdIsNotReused(): void
    {
        $other = LeadSource::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company()->getId(),
            'name' => $this->sourceName,
            'description' => 'another id',
            'is_active' => 1,
        ]);

        $lead = $this->createFromPage();
        $this->pull();

        $this->assertNotSame((int) $other->getId(), (int) $lead->leads_sources_id);
        $this->assertSame(
            (int) $lead->leads_sources_id,
            (int) Lead::getById($lead->getId())->leads_sources_id
        );
        $this->assertSame(2, $this->sources()->count());
    }

    public function testTheFallbackTriesAgainWhenTheAnnouncementFailed(): void
    {
        $this->createFromPage();
        $isDown = true;
        StoredWorkflow::creating(function () use (&$isDown): void {
            if ($isDown) {
                throw new RuntimeException('the workflow engine is down');
            }
        });
        $job = Queue::pushed(PullLeadCreatedFromPageJob::class)->sole()->withFakeQueueInteractions();

        $job->handle();
        $job->assertReleased();

        $isDown = false;
        $job->handle();

        $this->assertCount(1, $this->firedWith($this->created));
    }

    public function testTheFallbackDoesNothingOnceTheExtensionPulled(): void
    {
        $this->createFromPage();
        $this->pull();
        $this->vinSolutionsIsDown = true;

        Queue::pushed(PullLeadCreatedFromPageJob::class)->sole()->handle();

        $this->assertCount(1, $this->firedWith($this->created));
    }

    public function testTheOlderFirstMessageRouteStartsHoweverLateThePullRuns(): void
    {
        $this->typeId = 1;
        $olderRoute = $this->watchWorkflowEvent(WorkflowEnum::FAKE_CONTEXT->value, Lead::class);
        $previous = $this->company()->get('ai');
        $this->company()->set('ai', true);

        try {
            $lead = $this->createFromPage();
            $this->travel(20)->minutes();
            $job = Queue::pushed(PullLeadCreatedFromPageJob::class)->sole();
            $job->handle();
            $job->handle();
        } finally {
            $previous === null ? $this->company()->del('ai') : $this->company()->set('ai', $previous);
        }

        $this->assertCount(1, $this->firedWith($olderRoute));
        $this->assertTrue(new LeadConfigurationService()->holdsFirstMessage($lead));
    }

    /**
     * The couple shares one phone and has no email: matched by phone or name, they would become one person.
     */
    public function testThePullAddsNothingTwiceToAPageWithItsDetails(): void
    {
        $this->hasDetails = true;

        $lead = $this->createFromPage();

        $this->assertSame(1, $this->notes($lead, 'Vehicle of Interest Added'));
        $this->assertSame(0, $this->notes($lead, 'Trade In Added'), 'no VIN on the page: the pull announces it');
        $this->assertNotEmpty($lead->get(LeadCustomFieldEnum::TRADE_IN->value));
        $this->assertCount(0, $this->firedWith($this->created));
        $this->assertCount(0, $this->firedWith($this->aiTrigger));
        $coBuyer = $this->people($this->coBuyerId)->sole();

        $this->pull();
        $this->pull();

        $lead = Lead::getById($lead->getId());
        $this->assertSame(1, $this->notes($lead, 'Vehicle of Interest Added'));
        $this->assertSame(1, $this->notes($lead, 'Trade In Added'));
        $this->assertSame('3HGCM82633A004354', $lead->get(LeadCustomFieldEnum::TRADE_IN->value)['vin']);
        $this->assertTrue($this->people($this->coBuyerId)->sole()->is($coBuyer));
        $this->assertFalse($this->people()->sole()->is($coBuyer));
        $this->assertSame(
            [(int) $coBuyer->getId()],
            LeadParticipant::query()
                ->where('leads_id', $lead->getId())
                ->pluck('peoples_id')
                ->map(intval(...))
                ->all()
        );
        $this->assertCount(1, $this->firedWith($this->created));
        $this->assertCount(1, $this->firedWith($this->aiTrigger));
    }

    public function testOpeningAPulledLeadAgainAndAgainChangesNothing(): void
    {
        $this->hasDetails = true;
        $lead = $this->createFromPage();
        $this->pull();
        $events = [
            $this->watchWorkflowEvent(WorkflowEnum::UPDATED->value, Lead::class),
            $this->watchWorkflowEvent(WorkflowEnum::CREATED->value, People::class),
            $this->created,
            $this->aiTrigger,
        ];
        $before = $this->stateOf($lead);
        $firedBefore = array_map(fn (Rule $event): int => $this->firedWith($event)->count(), $events);

        foreach ([1, 2] as $opening) {
            $result = $this->syncPage();
            $this->assertFalse($result->leadCreated);
            $this->assertSame([], $result->warnings);
            $this->assertSame($before, $this->stateOf($lead), 'opening ' . $opening);
        }

        $this->assertSame($firedBefore, array_map(fn (Rule $event): int => $this->firedWith($event)->count(), $events));
        Queue::assertPushed(PullLeadCreatedFromPageJob::class, 1);
    }

    /**
     * Everything an opening could touch: the lead, its custom fields, its messages and its people.
     *
     * @return array<string, mixed>
     */
    private function stateOf(Lead $lead): array
    {
        $lead = Lead::getById($lead->getId());
        $people = [...$this->people()->all(), ...$this->people($this->coBuyerId)->all()];
        $fields = AppsCustomFields::query()
            ->where('model_name', Lead::class)
            ->where('entity_id', $lead->getId())
            ->orderBy('name')
            ->pluck('value', 'name')
            ->all();

        return [
            'lead' => array_diff_key($lead->getAttributes(), ['updated_at' => true]),
            'fields' => $fields,
            'messages' => Message::fromApp($lead->app)
                ->fromCompany($lead->company)
                ->whereHas('channels', fn ($query) => $query->where('entity_id', $lead->getId()))
                ->count(),
            'participants' => LeadParticipant::query()->where('leads_id', $lead->getId())->pluck('peoples_id')->all(),
            'contacts' => array_map(
                fn (People $person): array => $person->contacts()
                    ->orderBy('id')
                    ->get(['id', 'value', 'contacts_types_id', 'is_opt_out'])
                    ->toArray(),
                $people
            ),
        ];
    }

    private function notes(Lead $lead, string $title): int
    {
        return Message::fromApp($lead->app)
            ->fromCompany($lead->company)
            ->whereHas('channels', fn ($query) => $query->where('entity_id', $lead->getId()))
            ->get()
            ->filter(fn (Message $message): bool => str_contains((string) json_encode($message->message), $title))
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function pageDetails(): array
    {
        return ! $this->hasDetails ? [] : [
            'vehicle' => [
                'vin' => '1HGCM82633A004352',
                'year' => 2024,
                'make' => 'Make',
                'model' => 'Model',
                'condition' => 'N',
            ],
            'trade_in' => ['year' => 2018, 'make' => 'Old', 'model' => 'Car', 'mileage' => 0],
        ];
    }

    private function createFromPage(): Lead
    {
        $result = $this->syncPage();

        $this->assertTrue($result->leadCreated);

        return Lead::getById($result->lead->getId());
    }

    private function syncPage(): CrmLeadSyncResult
    {
        return new SyncCrmLeadAction(
            CrmLeadSync::from(
                app(Apps::class),
                auth()->user(),
                $this->company(),
                [
                    'request_id' => 'req-' . uniqid(),
                    'branch_id' => null,
                    'identity' => [
                        'type' => 'vinsolutions',
                        'client_id' => $this->clientId,
                        'lead_id' => $this->leadId,
                    ],
                    'customer' => [
                        'firstname' => 'Test',
                        'lastname' => 'Customer',
                        'phones' => ['cell' => '5550100101', 'home' => null, 'work' => null],
                        'emails' => $this->hasDetails ? [] : [$this->email()],
                        'address' => null,
                        'consent' => ['opt_out' => ['email' => false, 'phone' => false]],
                    ],
                    'lead' => [
                        'type' => ['id' => (string) $this->typeId, 'name' => 'Type'],
                        'source' => ['id' => $this->sourceId, 'name' => $this->sourceName],
                        'status' => 'ACTIVE',
                        'salesperson' => ['id' => '1', 'name' => null],
                        'created_at' => now('UTC')->format('Y-m-d\TH:i:s'),
                        ...$this->pageDetails(),
                    ],
                    'co_buyer' => ! $this->hasDetails ? null : [
                        'client_id' => $this->coBuyerId,
                        'firstname' => 'Co',
                        'lastname' => 'Buyer',
                        'phones' => ['cell' => '5550100101', 'home' => null, 'work' => null],
                        'emails' => [],
                    ],
                ]
            )
        )->execute();
    }

    private function pull(): array
    {
        return new PullLeadAction(app(Apps::class), $this->company(), auth()->user())->execute(
            leadId: (int) $this->leadId
        );
    }

    private function fakeClient(): void
    {
        $client = Mockery::mock('overload:' . Client::class);
        $client->shouldReceive('useDigitalShowRoomKey');
        $client->shouldReceive('put')->andReturn([]);
        $client->shouldReceive('get')->andReturnUsing(fn (string $path): array => match (true) {
            $this->vinSolutionsIsDown => throw new RuntimeException('VinSolutions is down'),
            str_starts_with($path, '/gateway/v1/organization/dealers') => [
                'Items' => [['DealerId' => 1, 'Name' => 'Dealer', 'City' => 'City', 'State' => 'FL']],
            ],
            str_starts_with($path, '/gateway/v1/tenant/user/id/') => [
                'UserId' => self::VIN_USER_ID,
                'UserGroup' => null,
                'UserTypes' => [],
                'EmailAddress' => 'rep@example.com',
                'FullName' => 'Rep',
                'FirstName' => 'Rep',
                'LastName' => 'Rep',
                'IlmAccess' => 'Rep',
            ],
            str_starts_with($path, '/gateway/v1/lead') => [
                'Leads' => [[
                    'LeadId' => (int) $this->leadId,
                    'CustomerId' => (int) $this->clientId,
                    'LeadSource' => $this->sourceId,
                    'LeadType' => $this->typeId,
                    'LeadStatusType' => 'Active',
                    'GroupCategory' => 'Waiting',
                    'CreatedUtc' => $this->leadCreatedAt,
                    'IsOnShowroom' => false,
                ]],
            ],
            str_starts_with($path, '/gateway/v1/contact/') && str_contains($path, $this->coBuyerId) => [[
                'ContactId' => (int) $this->coBuyerId,
                'ContactInformation' => [
                    'FirstName' => 'Co',
                    'LastName' => 'Buyer',
                    'Emails' => [],
                    'Phones' => [['Number' => '5550100101', 'PhoneType' => 'Cell', 'PhoneId' => 1]],
                ],
                'DealerTeam' => [],
            ]],
            str_starts_with($path, '/gateway/v1/contact/') => [[
                'ContactId' => (int) $this->clientId,
                'ContactInformation' => [
                    'FirstName' => 'Test',
                    'LastName' => 'Customer',
                    'Emails' => $this->hasDetails
                        ? []
                        : [['EmailAddress' => $this->email(), 'EmailType' => 'Primary']],
                    'Phones' => [['Number' => '5550100101', 'PhoneType' => 'Cell', 'PhoneId' => 1]],
                ],
                'DealerTeam' => [],
            ]],
            str_starts_with($path, '/leads/id/') => [
                'leadId' => (int) $this->leadId,
                'leadType' => $this->typeId === 1 ? 'INTERNET' : 'REFERRAL',
                'coBuyerContact' => $this->hasDetails
                    ? 'https://api.vinsolutions.com/contacts/id/' . $this->coBuyerId
                    : null,
            ],
            str_starts_with($path, '/leadSources/id/') => [
                'leadSourceId' => (int) $this->sourceId,
                'href' => '',
                'leadSourceName' => $this->sourceName,
            ],
            $path === '/leadTypes' => [
                'INTERNET',
                'WALK_IN',
                'PHONE',
                'IMPORT',
                'PARTS_ORDER',
                'SERVICE',
                'WEBSITE_CHAT',
                'WHOLESALE',
                'REFERRAL',
            ],
            str_starts_with($path, '/vehicles/interest') => $this->vehicleOfInterest(),
            str_starts_with($path, '/vehicles/trade') => ['href' => '', 'items' => ! $this->hasDetails ? [] : [
                ['vin' => '3HGCM82633A004354', 'year' => 2018, 'make' => 'Old', 'model' => 'Car', 'payOff' => 900],
            ]],
        });
    }

    private function vehicleOfInterest(): array
    {
        $this->createdWhenVehicleWasRead ??= $this->firedWith($this->created)->count();

        return [
            'href' => '',
            'items' => [[
                'year' => 2024,
                'make' => 'Make',
                'model' => 'Model',
                'inventoryType' => 'New',
                'autoEntity' => $this->hasDetails ? ['vin' => '1HGCM82633A004352'] : [],
            ]],
        ];
    }

    /**
     * @return Collection<int, Lead>
     */
    private function leads(): Collection
    {
        return Lead::getByCustomFieldBuilderTransactionSafe(
            CustomFieldEnum::LEADS->value,
            $this->leadId,
            $this->company()
        )->get();
    }

    /**
     * @return Collection<int, People>
     */
    private function people(?string $clientId = null): Collection
    {
        return People::getByCustomFieldBuilderTransactionSafe(
            CustomFieldEnum::CONTACT->value,
            $clientId ?? $this->clientId,
            $this->company()
        )->get();
    }

    private function sources(): Builder
    {
        return LeadSource::query()
            ->where('companies_id', $this->company()->getId())
            ->where('name', $this->sourceName);
    }

    private function email(): string
    {
        return 'crm.' . $this->leadId . '@example.com';
    }

    private function userKey(): string
    {
        return ConfigurationEnum::getUserKey($this->company(), auth()->user());
    }

    private function leadTypesCacheKey(): string
    {
        return 'vinsolutions-leads-type' . $this->company()->getId();
    }

    private function company(): CompanyInterface
    {
        return Companies::getById(auth()->user()->getCurrentCompany()->getId());
    }
}
