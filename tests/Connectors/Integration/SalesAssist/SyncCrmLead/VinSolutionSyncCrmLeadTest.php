<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssist\SyncCrmLead;

use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\SyncCrmLeadAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSyncResult;
use Kanvas\Connectors\SalesAssist\Enums\CrmLeadSyncOutcomeEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Jobs\PullLeadCreatedFromPageJob;
use Kanvas\Guild\Customers\Actions\SyncPeopleByThirdPartyCustomFieldAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Users\Models\UserConfig;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Workflow\Support\WatchesWorkflowEvents;

/**
 * Serial: it sets and restores a company setting, which is Redis-backed and shared by every parallel process.
 */
#[Group('serial')]
final class VinSolutionSyncCrmLeadTest extends TestCase
{
    use DatabaseTransactions;
    use WatchesWorkflowEvents;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem', 'intelligence', 'social', 'workflow'];

    private mixed $previousDealer = null;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake([PullLeadCreatedFromPageJob::class]);

        $this->previousDealer = $this->company()->get(CustomFieldEnum::COMPANY->value);
        $this->company()->set(CustomFieldEnum::COMPANY->value, '1');
    }

    protected function tearDown(): void
    {
        $key = CustomFieldEnum::COMPANY->value;
        $this->previousDealer === null
            ? $this->company()->del($key)
            : $this->company()->set($key, $this->previousDealer);

        parent::tearDown();
    }

    public function testCreatesThePeopleAndTheLead(): void
    {
        $input = $this->payload();

        $result = $this->sync($input);

        $this->assertSame(CrmLeadSyncOutcomeEnum::CREATED_ALL, $result->outcome);
        $this->assertSame(
            $input['identity']['client_id'],
            (string) $result->people->get(CustomFieldEnum::CONTACT->value)
        );
        $this->assertSame($input['identity']['lead_id'], (string) $result->lead->get(CustomFieldEnum::LEADS->value));
        $this->assertSame('REFERRAL', $result->lead->type->name);
        $this->assertSame('Active', $result->lead->status->name);
        $this->assertSame('5550100101', $result->people->getCellPhones()->first()->value);
    }

    public function testAKnownLeadIsOpened(): void
    {
        $input = $this->payload();
        $first = $this->sync($input);
        $peopleBefore = $this->rows(People::query())->count();
        $leadsBefore = $this->rows(Lead::query())->count();

        $second = $this->sync([...$input, 'request_id' => 'req-' . uniqid()]);

        $this->assertSame(CrmLeadSyncOutcomeEnum::OPENED, $second->outcome);
        $this->assertSame($first->lead->getId(), $second->lead->getId());
        $this->assertSame($peopleBefore, $this->rows(People::query())->count());
        $this->assertSame($leadsBefore, $this->rows(Lead::query())->count());
    }

    public function testAnUnmatchedSalespersonLeavesTheLeadToTheRep(): void
    {
        $result = $this->sync($this->payload());

        $this->assertTrue($result->leadCreated);
        $this->assertSame((int) auth()->user()->getId(), (int) $result->lead->leads_owner_id);
    }

    public function testAnUnmatchedSalespersonKeepsTheOwnerOfAnAdoptedLead(): void
    {
        $input = $this->payload();
        $owner = Users::factory()->create();
        $people = $this->createPeople($input['customer']['emails'][0]);
        $active = LeadStatus::firstOrCreateVisible('Active', app(Apps::class), $this->company());
        $lead = Lead::factory()
            ->withUserId(auth()->user()->getId())
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->withPeopleId($people->getId())
            ->create([
                'leads_status_id' => $active->getId(),
                'leads_owner_id' => $owner->getId(),
            ]);

        $result = $this->sync($input);

        $this->assertSame(CrmLeadSyncOutcomeEnum::ADOPTED, $result->outcome);
        $this->assertSame($lead->getId(), $result->lead->getId());
        $this->assertSame((int) $owner->getId(), (int) $result->lead->refresh()->leads_owner_id);
    }

    public function testANewSourceKeepsItsVinSolutionsId(): void
    {
        $input = $this->payload();

        $result = $this->sync($input);

        $this->assertSame($input['lead']['source']['name'], $result->lead->source->name);
        $this->assertSame($input['lead']['source']['id'], $result->lead->source->description);
    }

    public function testACreateUsesTheSharedActiveStatus(): void
    {
        $this->rows(LeadStatus::query())->where('name', 'Active')->delete();
        $shared = LeadStatus::firstOrCreate(
            ['apps_id' => 0, 'companies_id' => 0, 'name' => 'Active', 'is_deleted' => 0],
            ['is_default' => 1]
        );

        $result = $this->sync($this->payload());

        $this->assertSame(0, $this->rows(LeadStatus::query())->where('name', 'Active')->count());
        $this->assertSame($shared->name, $result->lead->status->name);
        $this->assertSame(0, (int) $result->lead->status->companies_id);
    }

    public function testThePageDetailsAreSavedOnCreate(): void
    {
        $agent = $this->linkedUser(501);
        $manager = $this->linkedUser(502);
        $input = $this->withDetails();

        $result = $this->sync($input);

        $this->assertSame([], $result->warnings);
        $lead = Lead::getById($result->lead->getId());
        $vehicle = $lead->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value);
        $this->assertSame('1HGCM82633A004352', $vehicle['vin']);
        $this->assertSame('S100', $vehicle['stockNumber']);
        $this->assertTrue($vehicle['isNew']);
        $this->assertSame('Blue', $vehicle['exteriorColor']);
        $this->assertSame(30000, $vehicle['price']);
        $trade = $lead->get(LeadCustomFieldEnum::TRADE_IN->value);
        $this->assertSame(2018, $trade['year']);
        $this->assertSame('Good', $trade['condition']);
        $this->assertNull($trade['mileage'], 'VinSolutions writes what it does not have as 0');
        $this->assertSame((int) $agent->getId(), (int) $lead->get(CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value));
        $this->assertTrue($agent->isFollowing($lead));
        $this->assertSame($manager->fullName(), $lead->get(CustomFieldEnum::LEAD_MANAGER->value));
        $this->assertTrue($lead->isConnectedOnCrm());
        $this->assertSame('Co', $this->coBuyers($lead)->sole()->people->firstname);
    }

    public function testADetailTheCrmDidNotGiveChangesNothing(): void
    {
        $this->linkedUser(501);
        $this->linkedUser(502);
        $input = $this->withDetails();
        $lead = $this->sync($input)->lead;
        $fields = [
            CustomFieldEnum::VEHICLE_OF_INTEREST->value,
            LeadCustomFieldEnum::TRADE_IN->value,
            CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value,
            CustomFieldEnum::LEAD_MANAGER->value,
        ];
        $before = array_map(fn (string $field): mixed => Lead::getById($lead->getId())->get($field), $fields);

        $again = [...$input, 'request_id' => 'req-' . uniqid(), 'co_buyer' => null];
        foreach (['vehicle', 'trade_in', 'bd_agent', 'manager', 'contacted_at'] as $key) {
            $again['lead'][$key] = null;
        }
        $result = $this->sync($again);

        $lead = Lead::getById($lead->getId());
        $this->assertSame([], $result->warnings);
        $this->assertSame($before, array_map(fn (string $field): mixed => $lead->get($field), $fields));
        $this->assertTrue($lead->isConnectedOnCrm());
        $this->assertCount(1, $this->coBuyers($lead));
    }

    public function testADetailThatCannotBeSavedDoesNotLoseTheLead(): void
    {
        $input = $this->payload();
        $input['lead'] += [
            'vehicle' => 'not a vehicle',
            'trade_in' => 5,
            'bd_agent' => 'someone',
            'manager' => 'someone',
            'contacted_at' => 'not a date',
        ];
        $input['co_buyer'] = [
            'client_id' => $input['identity']['client_id'],
            'firstname' => 'Co',
            'lastname' => 'Buyer',
        ];

        $result = $this->sync($input);

        $this->assertTrue($result->leadCreated);
        $this->assertSame(
            ['lead.vehicle', 'lead.trade_in', 'lead.bd_agent', 'lead.manager', 'lead.contacted_at', 'co_buyer'],
            array_column($result->warnings, 'field')
        );
        $this->assertSame(['detail_not_saved'], array_values(array_unique(array_column($result->warnings, 'code'))));
        $this->assertCount(0, $this->coBuyers($result->lead));
    }

    public function testAMemberWithNoLinkedUserIsLeftToThePull(): void
    {
        $input = $this->payload();
        $input['lead'] += ['bd_agent' => ['id' => 501, 'name' => null], 'manager' => ['id' => 502, 'name' => null]];

        $result = $this->sync($input);

        $this->assertSame([], $result->warnings);
        $this->assertNull($result->lead->get(CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value));
        $this->assertNull($result->lead->get(CustomFieldEnum::LEAD_MANAGER->value), 'never the id: documents print it');
    }

    public function testAVehicleTheLeadAlreadyHasIsKept(): void
    {
        $input = $this->payload();
        $lead = $this->sync($input)->lead;
        $pulled = ['vin' => '2HGCM82633A004353', 'autoEntity' => ['cost' => 1]];
        $pulledTrade = ['vin' => '3HGCM82633A004354', 'payOff' => 900];
        $lead->set(CustomFieldEnum::VEHICLE_OF_INTEREST->value, $pulled);
        $lead->set(LeadCustomFieldEnum::TRADE_IN->value, $pulledTrade);

        $details = $this->withDetails();
        $this->sync([
            ...$input,
            'request_id' => 'req-' . uniqid(),
            'lead' => [...$input['lead'], ...$details['lead'], 'source' => $input['lead']['source']],
        ]);

        $lead = Lead::getById($lead->getId());
        $this->assertSame($pulled, $lead->get(CustomFieldEnum::VEHICLE_OF_INTEREST->value));
        $this->assertSame($pulledTrade, $lead->get(LeadCustomFieldEnum::TRADE_IN->value));
    }

    public function testOpeningALeadAgainKeepsWhatThePullWrote(): void
    {
        $this->linkedUser(502);
        $input = $this->withDetails();
        $lead = $this->sync($input)->lead;
        $type = LeadType::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company()->getId(),
            'name' => 'WEBSITE_CHAT',
            'description' => 'WEBSITE_CHAT',
            'is_active' => 1,
        ]);
        $lead->forceFill(['leads_types_id' => $type->getId()])->saveOrFail();
        $lead->setConnectedOnCrm(false);
        $lead->set(CustomFieldEnum::LEAD_MANAGER->value, 'Pulled Name');

        $this->sync([
            ...$input,
            'request_id' => 'req-' . uniqid(),
            'lead' => [...$input['lead'], 'source' => ['id' => '1', 'name' => 'Another ' . uniqid()]],
        ]);

        $opened = Lead::getById($lead->getId());
        $this->assertSame((int) $type->getId(), (int) $opened->leads_types_id);
        $this->assertSame((int) $lead->leads_sources_id, (int) $opened->leads_sources_id);
        $this->assertFalse($opened->isConnectedOnCrm());
        $this->assertSame('Pulled Name', $opened->get(CustomFieldEnum::LEAD_MANAGER->value));
    }

    public function testAnotherRepOpeningAKnownLeadWritesNothing(): void
    {
        $this->linkedUser(501);
        $this->linkedUser(502);
        $input = $this->withDetails();
        $input['customer']['consent'] = ['opt_out' => ['email' => true, 'phone' => true]];
        $this->sync($input);
        $onPeople = $this->watchWorkflowEvent(WorkflowEnum::CREATE_CUSTOM_FIELD->value, People::class);
        $onLead = $this->watchWorkflowEvent(WorkflowEnum::CREATE_CUSTOM_FIELD->value, Lead::class);
        $company = $this->company();
        $rep = $this->linkedUser(503);
        $this->actingAs($rep);
        $rep->getCurrentBranch();
        $this->travel(5)->minutes();

        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $writes[] = $query->sql;
            }
        });
        $request = CrmLeadSync::from(
            app(Apps::class),
            $rep,
            $company,
            [...$input, 'request_id' => 'req-' . uniqid()]
        );
        $result = new SyncCrmLeadAction($request)->execute();

        $this->assertSame(CrmLeadSyncOutcomeEnum::OPENED, $result->outcome);
        $this->assertSame([], $writes);
        $this->assertCount(0, $this->firedWith($onPeople));
        $this->assertCount(0, $this->firedWith($onLead));
    }

    public function testACoBuyerAPullIsSavingIsLeftToItAndNotReported(): void
    {
        Exceptions::fake();
        $input = $this->withDetails();
        $lock = Cache::lock(
            SyncPeopleByThirdPartyCustomFieldAction::lockKey(
                app(Apps::class),
                $this->company(),
                CustomFieldEnum::CONTACT->value,
                $input['co_buyer']['client_id']
            ),
            30
        );
        $lock->get();

        try {
            $first = $this->sync($input);
            $lock->release();
            $second = $this->sync([...$input, 'request_id' => 'req-' . uniqid()]);
            $lock->get();
            $third = $this->sync([...$input, 'request_id' => 'req-' . uniqid()]);
        } finally {
            $lock->release();
        }

        $this->assertTrue($first->leadCreated);
        $this->assertSame(['co_buyer'], array_column($first->warnings, 'field'));
        $this->assertSame([], $second->warnings);
        $this->assertSame([], $third->warnings, 'one already in Kanvas needs no lock');
        Exceptions::assertNothingReported();
    }

    public function testAnIncompleteCoBuyerIsNotReportedOnEveryOpening(): void
    {
        Exceptions::fake();
        $input = $this->withDetails();
        $input['co_buyer']['lastname'] = null;

        $result = $this->sync($input);

        $this->assertSame([['code' => 'detail_not_saved', 'field' => 'co_buyer']], $result->warnings);
        Exceptions::assertNothingReported();
    }

    public function testAnAgentKanvasRefusesIsReportedOnceAndNotOnEveryOpening(): void
    {
        $this->linkedUser(501, isInTheApp: false);
        $input = $this->withDetails();

        $first = $this->sync($input);
        $second = $this->sync([...$input, 'request_id' => 'req-' . uniqid()]);

        $this->assertSame(['lead.bd_agent'], array_column($first->warnings, 'field'));
        $this->assertSame([], $second->warnings);
    }

    public function testACoBuyerWithNoLeadToJoinIsSkippedWithAWarning(): void
    {
        $input = $this->withDetails();
        $input['identity']['lead_id'] = null;

        $result = $this->sync($input);

        $this->assertNull($result->lead);
        $this->assertContains(['code' => 'lead_required', 'field' => 'co_buyer'], $result->warnings);
    }

    public function testACoBuyerWhoDeclinedIsOptedOutAndTheBuyerIsNot(): void
    {
        $input = $this->withDetails();
        $input['co_buyer']['consent'] = ['opt_out' => ['email' => false, 'phone' => true]];

        $result = $this->sync($input);

        $coBuyer = $this->coBuyers($result->lead)->sole()->people;
        $this->assertTrue((bool) $coBuyer->getCellPhones()->first()->is_opt_out);
        $this->assertFalse((bool) $result->people->getCellPhones()->first()->is_opt_out);
    }

    private function sync(array $input): CrmLeadSyncResult
    {
        return new SyncCrmLeadAction(
            CrmLeadSync::from(
                app(Apps::class),
                auth()->user(),
                $this->company(),
                $input
            )
        )->execute();
    }

    /**
     * What the extension sends from a VinSolutions lead page. No user is linked to the salesperson's id.
     */
    private function payload(): array
    {
        return [
            'request_id' => 'req-' . uniqid(),
            'branch_id' => null,
            'identity' => [
                'type' => 'vinsolutions',
                'client_id' => (string) random_int(100000000, 999999999),
                'lead_id' => (string) random_int(100000000, 999999999),
            ],
            'customer' => [
                'firstname' => 'Test',
                'lastname' => 'Customer',
                'phones' => ['cell' => '5550100101', 'home' => null, 'work' => null],
                'emails' => ['crm.' . uniqid() . '@example.com'],
                'address' => null,
                'consent' => ['opt_out' => ['email' => false, 'phone' => false]],
            ],
            'lead' => [
                'type' => ['id' => '9', 'name' => 'Referral'],
                'source' => ['id' => (string) random_int(100000, 999999), 'name' => 'Source ' . uniqid()],
                'status' => 'ACTIVE',
                'salesperson' => ['id' => (string) random_int(100000000, 999999999), 'name' => null],
                'created_at' => now('UTC')->format('Y-m-d\TH:i:s'),
            ],
        ];
    }

    private function withDetails(): array
    {
        $input = $this->payload();
        $input['lead'] += [
            'vehicle' => [
                'vin' => '1HGCM82633A004352',
                'stock_number' => 'S100',
                'year' => 2025,
                'make' => 'Make',
                'model' => 'Model',
                'trim' => 'LX',
                'mileage' => 12,
                'condition' => 'N',
                'price' => 30000,
                'exterior_color' => 'Blue',
                'interior_color' => null,
                'engine' => 'V6',
                'transmission' => 'Automatic',
                'drivetrain' => 'AWD',
                'body_style' => 'SUV',
                'doors' => 4,
            ],
            'trade_in' => [
                'year' => 2018,
                'make' => 'Old',
                'model' => 'Car',
                'trim' => null,
                'mileage' => 0,
                'transmission' => null,
                'value' => 0,
                'condition' => 'Good',
            ],
            'bd_agent' => ['id' => 501, 'name' => null],
            'manager' => ['id' => 502, 'name' => null],
            'contacted_at' => now('UTC')->subHour()->format('Y-m-d\TH:i:s'),
        ];
        $input['co_buyer'] = [
            'client_id' => (string) random_int(100000000, 999999999),
            'firstname' => 'Co',
            'lastname' => 'Buyer',
            'phones' => ['cell' => '5550100101', 'home' => null, 'work' => null],
            'emails' => [],
            'address' => null,
            'consent' => ['opt_out' => ['email' => false, 'phone' => false]],
        ];

        return $input;
    }

    private function linkedUser(int $vinUserId, bool $isInTheApp = true): Users
    {
        $user = Users::factory()->create();

        if ($isInTheApp) {
            $this->company()->associateUser($user, 1, $this->company()->defaultBranch);
            $this->company()->associateUserApp($user, app(Apps::class), 1);
        }

        UserConfig::insert([
            'users_id' => $user->getId(),
            'name' => ConfigurationEnum::getUserKey($this->company(), $user),
            'value' => (string) $vinUserId,
        ]);

        return $user;
    }

    /**
     * @return Collection<int, LeadParticipant>
     */
    private function coBuyers(Lead $lead): Collection
    {
        return LeadParticipant::query()->where('leads_id', $lead->getId())->where('is_deleted', 0)->get();
    }

    private function createPeople(string $email): People
    {
        $people = People::factory()
            ->withUserId(auth()->user()->getId())
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company()->getId())
            ->create(['firstname' => 'Test', 'lastname' => 'Customer']);
        $people->contacts()->create(['contacts_types_id' => 1, 'value' => $email, 'weight' => 0]);

        return $people;
    }

    private function rows(Builder $query): Builder
    {
        return $query->where('companies_id', $this->company()->getId());
    }

    private function company(): CompanyInterface
    {
        return Companies::getById(auth()->user()->getCurrentCompany()->getId());
    }
}
