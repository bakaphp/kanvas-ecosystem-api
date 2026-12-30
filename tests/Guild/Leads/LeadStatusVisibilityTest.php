<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\DriveCentric\DataTransferObject\Lead as DriveCentricLead;
use Kanvas\Connectors\SalesAssist\Services\LeadCatalogResolver;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleData;
use Kanvas\Guild\Deals\Actions\CreateDealAction;
use Kanvas\Guild\Deals\Actions\UpdateDealAction;
use Kanvas\Guild\Deals\DataTransferObject\Deal as DealData;
use Kanvas\Guild\Leads\Actions\CreateLeadAction;
use Kanvas\Guild\Leads\Actions\UpdateLeadAction;
use Kanvas\Guild\Leads\DataTransferObject\Lead as LeadData;
use Kanvas\Guild\Leads\DataTransferObject\LeadUpdateInput;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

final class LeadStatusVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    public function testAnUpdateMayResendAStatusThatIsNoLongerVisible(): void
    {
        $status = $this->makeStatus();
        $lead = new CreateLeadAction($this->leadDto($status->getId()))->execute();
        $status->update(['is_deleted' => 1]);

        $this->assertSame($status->getId(), (int) $this->updateLead($lead, $status->getId())->leads_status_id);
    }

    public function testADealUpdateMayResendAStatusThatIsNoLongerVisible(): void
    {
        $status = $this->makeStatus();
        $deal = new CreateDealAction($this->dealDto($status->getId()))->execute();
        $status->update(['is_deleted' => 1]);

        $updated = new UpdateDealAction($deal, $this->dealDto($status->getId()))->execute();
        $this->assertSame($status->getId(), (int) $updated->status_id);
    }

    public function testALookupByNameSkipsForeignAndDeletedStatuses(): void
    {
        $name = fake()->uuid();
        $this->makeStatus($name, companyId: $this->company()->getId() + 1);
        $this->makeStatus($name, appId: app(Apps::class)->getId() + 1, companyId: 0);
        $this->makeStatus($name, isDeleted: 1);

        $this->assertNull(LeadStatus::findVisibleByName($name, app(Apps::class), $this->company()));

        $created = LeadStatus::firstOrCreateVisible($name, app(Apps::class), $this->company());
        $this->assertSame($this->company()->getId(), (int) $created->companies_id);
        $this->assertSame(
            $created->getId(),
            LeadStatus::firstOrCreateVisible($name, app(Apps::class), $this->company())->getId()
        );
    }

    public function testTheCompanysOwnStatusWinsOverAGlobalOneWithTheSameName(): void
    {
        $name = fake()->uuid();
        $global = $this->makeStatus($name, appId: 0, companyId: 0);
        $this->assertSame(
            $global->getId(),
            LeadStatus::firstOrCreateVisible($name, app(Apps::class), $this->company())->getId()
        );

        $own = $this->makeStatus($name);
        $this->assertSame(
            $own->getId(),
            LeadStatus::findVisibleByName($name, app(Apps::class), $this->company())?->getId()
        );
    }

    public function testAConnectorLeadIsCreatedWhenAnotherCompanyOwnsTheSameStatusName(): void
    {
        $stage = fake()->uuid();
        $foreign = $this->makeStatus($stage, companyId: $this->company()->getId() + 1);

        $dto = DriveCentricLead::fromDriveCentric(
            [
                'customers' => [[
                    'id' => fake()->uuid(),
                    'firstName' => fake()->firstName(),
                    'lastName' => fake()->lastName(),
                ]],
                'pipelineStage' => $stage,
                'identifiers' => [['type' => 'CrmId', 'value' => fake()->uuid()]],
            ],
            app(Apps::class),
            $this->company(),
            auth()->user()
        );
        $lead = new CreateLeadAction($dto)->execute();

        $this->assertNotSame($foreign->getId(), (int) $lead->leads_status_id);
        $this->assertSame($stage, $lead->status()->firstOrFail()->name);
    }

    public function testTheCatalogResolverDoesNotReturnADeletedStatus(): void
    {
        $deleted = $this->makeStatus(isDeleted: 1);
        $id = new LeadCatalogResolver(app(Apps::class), $this->company())->statusId($deleted->name);

        $this->assertNotSame($deleted->getId(), $id);
        $this->assertSame($id, LeadStatus::getVisibleById($id, app(Apps::class), $this->company())->getId());
    }

    private function company(): Companies
    {
        return auth()->user()->getCurrentCompany();
    }

    private function makeStatus(
        ?string $name = null,
        ?int $appId = null,
        ?int $companyId = null,
        int $isDeleted = 0
    ): LeadStatus {
        return LeadStatus::create([
            'apps_id' => $appId ?? app(Apps::class)->getId(),
            'companies_id' => $companyId ?? $this->company()->getId(),
            'name' => $name ?? fake()->uuid(),
            'is_default' => 0,
            'is_deleted' => $isDeleted,
        ]);
    }

    private function updateLead(Lead $lead, int $statusId): Lead
    {
        return new UpdateLeadAction(
            $lead,
            LeadUpdateInput::from([
                'branch_id' => $lead->companies_branches_id,
                'title' => $lead->title,
                'people_id' => $lead->people_id,
                'status_id' => $statusId,
            ]),
            auth()->user()
        )->execute();
    }

    private function dealDto(int $statusId): DealData
    {
        return new DealData(
            app: app(Apps::class),
            company: $this->company(),
            user: auth()->user(),
            title: fake()->uuid(),
            statusId: $statusId,
        );
    }

    private function leadDto(int $statusId): LeadData
    {
        $branch = $this->company()->branch;

        return new LeadData(
            app: app(Apps::class),
            branch: $branch,
            user: auth()->user(),
            title: fake()->uuid(),
            pipeline_stage_id: 0,
            people: new PeopleData(
                app: app(Apps::class),
                branch: $branch,
                user: auth()->user(),
                firstname: fake()->firstName(),
                contacts: Contact::collect([], DataCollection::class),
                address: Address::collect([], DataCollection::class),
                lastname: fake()->lastName(),
                runWorkflow: false,
            ),
            status_id: $statusId,
            runWorkflow: false,
        );
    }
}
