<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssist\SyncCrmLead;

use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\SyncCrmLeadAction;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSync;
use Kanvas\Connectors\SalesAssist\DataTransferObject\CrmLeadSyncResult;
use Kanvas\Connectors\SalesAssist\Enums\CrmLeadSyncOutcomeEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Jobs\PullLeadCreatedFromPageJob;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Serial: it sets and restores a company setting, which is Redis-backed and shared by every parallel process.
 */
#[Group('serial')]
final class VinSolutionSyncCrmLeadTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem', 'intelligence', 'social'];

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
