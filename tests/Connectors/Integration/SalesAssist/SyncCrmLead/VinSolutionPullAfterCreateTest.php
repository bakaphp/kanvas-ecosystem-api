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
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\SyncCrmLeadAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Actions\PullLeadAction;
use Kanvas\Connectors\VinSolution\Client;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadSource;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\Models\Rule;
use Mockery;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;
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
    use WatchesWorkflowEvents;

    private const int VIN_USER_ID = 777;

    protected $connectionsToTransact = [null, 'workflow'];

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

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->clientId = (string) random_int(100000000, 999999999);
        $this->leadId = (string) random_int(100000000, 999999999);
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

    private function createFromPage(): Lead
    {
        $result = new SyncCrmLeadAction(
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
                        'emails' => [$this->email()],
                        'address' => null,
                        'consent' => ['opt_out' => ['email' => false, 'phone' => false]],
                    ],
                    'lead' => [
                        'type' => ['id' => '9', 'name' => 'Referral'],
                        'source' => ['id' => $this->sourceId, 'name' => $this->sourceName],
                        'status' => 'ACTIVE',
                        'salesperson' => ['id' => '1', 'name' => null],
                        'created_at' => now('UTC')->format('Y-m-d\TH:i:s'),
                    ],
                ]
            )
        )->execute();

        $this->assertTrue($result->leadCreated);

        return Lead::getById($result->lead->getId());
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
            str_starts_with($path, '/gateway/v1/lead?') => [
                'Leads' => [[
                    'LeadId' => (int) $this->leadId,
                    'CustomerId' => (int) $this->clientId,
                    'LeadSource' => $this->sourceId,
                    'LeadType' => 9,
                    'LeadStatusType' => 'Active',
                    'GroupCategory' => 'Waiting',
                    'CreatedUtc' => now('UTC')->toIso8601String(),
                    'IsOnShowroom' => false,
                ]],
            ],
            str_starts_with($path, '/gateway/v1/contact/') => [[
                'ContactId' => (int) $this->clientId,
                'ContactInformation' => [
                    'FirstName' => 'Test',
                    'LastName' => 'Customer',
                    'Emails' => [['EmailAddress' => $this->email(), 'EmailType' => 'Primary']],
                    'Phones' => [['Number' => '5550100101', 'PhoneType' => 'Cell', 'PhoneId' => 1]],
                ],
                'DealerTeam' => [],
            ]],
            str_starts_with($path, '/leads/id/') => ['leadId' => (int) $this->leadId, 'leadType' => 'REFERRAL'],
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
            str_starts_with($path, '/vehicles/trade') => ['href' => '', 'items' => []],
        });
    }

    private function vehicleOfInterest(): array
    {
        $this->createdWhenVehicleWasRead ??= $this->firedWith($this->created)->count();

        return [
            'href' => '',
            'items' => [['year' => 2024, 'make' => 'Make', 'model' => 'Model', 'inventoryType' => 'New']],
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
    private function people(): Collection
    {
        return People::getByCustomFieldBuilderTransactionSafe(
            CustomFieldEnum::CONTACT->value,
            $this->clientId,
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
