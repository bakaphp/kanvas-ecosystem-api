<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotCompanyAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotContactAction;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Jobs\ReconcileHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\Jobs\SyncHubSpotObjectJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Organizations\Actions\CreateOrganizationAction;
use Kanvas\Guild\Organizations\DataTransferObject\Organization as OrganizationData;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\HubSpot\Concerns\ConnectsHubSpot;
use Tests\TestCase;

#[Group('serial')]
final class HubSpotCompaniesTest extends TestCase
{
    use ConnectsHubSpot;
    use DatabaseTransactions;

    private const int HUB = 4343;

    protected $connectionsToTransact = [null, 'workflow', 'inventory', 'crm', 'social'];

    private IntegrationsCompany $row;

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHubSpot();
        $this->row = $this->connectHubSpot(self::HUB);
        $this->grantCompanies();
        $this->name = 'Hevia Export ' . random_int(100_000, 999_999);
    }

    protected function tearDown(): void
    {
        $this->tearDownHubSpot();
        parent::tearDown();
    }

    public function test_a_company_becomes_an_organization_with_its_linked_people(): void
    {
        $person = $this->linkedPerson('8');
        $this->fakeCompany([
            'name' => $this->name,
            'phone' => '809-555-0100',
            'address' => 'Calle 1',
            'city' => 'Santo Domingo',
            'country' => 'DO',
        ], contacts: ['8', '9']);

        $organization = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();

        $this->assertSame($this->name, $organization->name);
        $this->assertSame('Calle 1, Santo Domingo, DO', $organization->address);
        $this->assertNotNull($organization->phone);
        $this->assertSame('31', $this->links()->objectId($organization, CustomFieldEnum::COMPANY_ID));
        $this->assertSame([$person->getId()], $organization->peoples()->pluck('peoples.id')->all());
    }

    public function test_an_organization_of_the_same_name_in_kanvas_is_left_alone_and_hubspot_changes_win_after(): void
    {
        $existing = new CreateOrganizationAction(new OrganizationData(
            company: $this->company,
            user: $this->company->user,
            app: $this->kanvasApp,
            name: $this->name,
            address: 'Kanvas address',
            runWorkflow: false,
        ))->execute();

        $this->fakeCompany(['name' => $this->name, 'address' => 'HubSpot address', 'phone' => '809-555-0100']);
        $organization = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();

        $this->assertNotSame($existing->getId(), $organization->getId());
        $this->assertSame('Kanvas address', $existing->refresh()->address);
        $this->assertNull($this->links()->objectId($existing, CustomFieldEnum::COMPANY_ID));
        $this->assertSame('HubSpot address', $organization->address);

        $this->fakeCompany(['name' => '', 'address' => 'Moved address', 'phone' => '809-555-0100']);
        new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();
        $organization->refresh();

        $this->assertSame('Moved address', $organization->address);
        $this->assertSame($this->name, $organization->name);
    }

    public function test_two_companies_with_one_name_get_their_own_organizations(): void
    {
        $this->fakeCompany(['name' => $this->name]);
        $first = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();

        $this->fakeHubSpot([
            'GET /crm/v3/objects/companies/32' => ['id' => '32', 'properties' => ['name' => $this->name]],
            'GET /crm/v4/objects/companies/32/associations/contacts' => ['results' => []],
        ]);
        $second = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '32')->execute();

        $this->assertNotSame($first->getId(), $second->getId());
        $this->assertSame('31', $this->links()->objectId($first->refresh(), CustomFieldEnum::COMPANY_ID));
        $this->assertSame('32', $this->links()->objectId($second, CustomFieldEnum::COMPANY_ID));
    }

    public function test_a_kanvas_merge_moves_the_link_to_the_survivor_and_only_real_changes_are_written(): void
    {
        $this->fakeCompany(['name' => $this->name, 'phone' => '809-555-0100']);
        $merged = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();
        $survivor = new CreateOrganizationAction(new OrganizationData(
            company: $this->company,
            user: $this->company->user,
            app: $this->kanvasApp,
            name: $this->name . ' Kanvas',
            runWorkflow: false,
        ))->execute();
        $this->mergeInto($merged, $survivor);

        $this->fakeCompany(['name' => $this->name, 'phone' => '809-555-0100', 'address' => 'Calle 2']);
        $organization = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();

        $this->assertSame($survivor->getId(), $organization->getId());
        $this->assertSame('31', $this->links()->objectId($survivor->refresh(), CustomFieldEnum::COMPANY_ID));
        $this->assertNull($this->links()->objectId($merged->refresh(), CustomFieldEnum::COMPANY_ID));
        $this->assertSame($this->name . ' Kanvas', $survivor->name);
        $this->assertSame('Calle 2', $survivor->address);
    }

    public function test_a_company_deleted_in_hubspot_after_a_kanvas_merge_keeps_its_link_on_the_survivor(): void
    {
        $this->fakeCompany(['name' => $this->name]);
        $merged = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();
        $survivor = new CreateOrganizationAction(new OrganizationData(
            company: $this->company,
            user: $this->company->user,
            app: $this->kanvasApp,
            name: $this->name . ' Kanvas',
            runWorkflow: false,
        ))->execute();
        $this->mergeInto($merged, $survivor);

        $this->fakeHubSpot([]);
        $this->assertNull(new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute());

        $survivor->refresh();
        $this->assertSame('31', $this->links()->objectId($survivor, CustomFieldEnum::COMPANY_ID));
        $this->assertTrue(HubSpotLink::isDeleted($survivor, CustomFieldEnum::COMPANY_ID));
    }

    public function test_a_merge_into_another_hubspot_companys_organization_gives_this_one_its_own_again(): void
    {
        $this->fakeCompany(['name' => $this->name]);
        $first = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();
        $routes = [
            'GET /crm/v3/objects/companies/32' => ['id' => '32', 'properties' => ['name' => $this->name]],
            'GET /crm/v4/objects/companies/32/associations/contacts' => ['results' => []],
        ];
        $this->fakeHubSpot($routes);
        $second = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '32')->execute();
        $this->mergeInto($second, $first);

        $this->fakeHubSpot($routes);
        $organization = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '32')->execute();

        $this->assertNotContains($organization->getId(), [$first->getId(), $second->getId()]);
        $this->assertSame('31', $this->links()->objectId($first->refresh(), CustomFieldEnum::COMPANY_ID));
        $this->assertSame('32', $this->links()->objectId($organization, CustomFieldEnum::COMPANY_ID));
        $this->assertNull($this->links()->objectId($second->refresh(), CustomFieldEnum::COMPANY_ID));
    }

    public function test_a_synced_contact_joins_the_organization_of_its_company(): void
    {
        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/8' => [
                'id' => '8',
                'properties' => ['firstname' => 'Armando', 'email' => 'armando-' . Str::random(6) . '@example.test'],
            ],
            'GET /crm/v4/objects/contacts/8/associations/companies' => ['results' => [['toObjectId' => 31]]],
            ...$this->companyRoutes(['name' => $this->name], contacts: ['8']),
        ]);

        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '8')->execute();

        $organization = $this->links()->find(Organization::class, CustomFieldEnum::COMPANY_ID, '31');
        $this->assertSame($this->name, $organization->name);
        $this->assertSame([$organization->getId()], $person->organizations()->pluck('organizations.id')->all());
    }

    public function test_an_account_that_never_granted_companies_syncs_contacts_without_asking_for_them(): void
    {
        $this->company->set(ConfigurationEnum::SCOPES->value, 'oauth crm.objects.contacts.read');
        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/8' => ['id' => '8', 'properties' => ['firstname' => 'Armando']],
        ]);

        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '8')->execute();

        $this->assertInstanceOf(People::class, $person);
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'compan'));
    }

    public function test_a_companies_scope_hubspot_refuses_does_not_fail_the_contact(): void
    {
        $this->fakeHubSpot([
            'GET /crm/v3/objects/contacts/8' => ['id' => '8', 'properties' => ['firstname' => 'Armando']],
            'GET /crm/v4/objects/contacts/8/associations/companies' => fn () => Http::response(
                ['category' => 'MISSING_SCOPES'],
                403
            ),
        ]);

        $person = new SyncHubSpotContactAction($this->hubSpotConnection(), '8')->execute();

        $this->assertInstanceOf(People::class, $person);
    }

    public function test_a_company_deleted_in_hubspot_keeps_its_organization_with_a_marker(): void
    {
        $this->fakeCompany(['name' => $this->name]);
        $organization = new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute();

        $this->fakeHubSpot([]);
        $this->assertNull(new SyncHubSpotCompanyAction($this->hubSpotConnection(), '31')->execute());

        $organization->refresh();
        $this->assertFalse((bool) $organization->is_deleted);
        $this->assertTrue(HubSpotLink::isDeleted($organization, CustomFieldEnum::COMPANY_ID));
    }

    public function test_the_reconciler_pulls_companies_only_where_the_scope_was_granted(): void
    {
        Queue::fake([SyncHubSpotObjectJob::class]);
        $routes = [
            'GET /crm/v3/owners' => ['results' => []],
            'GET /crm/v3/pipelines/deals' => ['results' => []],
            'POST /crm/v3/objects/companies/search' => [
                'results' => [['id' => '31', 'properties' => ['hs_lastmodifieddate' => now()->toIso8601String()]]],
            ],
            'POST /crm/v3/objects/*/search' => ['results' => []],
        ];

        $this->fakeHubSpot($routes);
        new ReconcileHubSpotConnectionJob($this->row, $this->kanvasApp)->handle();
        Queue::assertPushed(
            SyncHubSpotObjectJob::class,
            fn (SyncHubSpotObjectJob $job): bool => $job->objectTypeId === ObjectTypeEnum::COMPANY->value
                && $job->objectId === '31'
        );

        Queue::fake([SyncHubSpotObjectJob::class]);
        $this->company->set(ConfigurationEnum::SCOPES->value, 'oauth crm.objects.contacts.read');
        $this->fakeHubSpot($routes);
        new ReconcileHubSpotConnectionJob($this->row, $this->kanvasApp)->handle();
        Queue::assertNotPushed(
            SyncHubSpotObjectJob::class,
            fn (SyncHubSpotObjectJob $job): bool => $job->objectTypeId === ObjectTypeEnum::COMPANY->value
        );
    }

    /**
     * What a Guild merge leaves behind: the merged-away organization soft-deleted, pointing at the survivor.
     */
    private function mergeInto(Organization $merged, Organization $survivor): void
    {
        $merged->is_deleted = 1;
        $merged->merged_into_organization_id = $survivor->getId();
        $merged->saveOrFail();
    }

    private function grantCompanies(): void
    {
        $this->company->set(
            ConfigurationEnum::SCOPES->value,
            'oauth crm.objects.contacts.read ' . HubSpotConnection::COMPANIES_SCOPE
        );
    }

    private function linkedPerson(string $contactId): People
    {
        $person = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $this->links()->set($person, CustomFieldEnum::CONTACT_ID, $contactId);

        return $person;
    }

    /**
     * @param array<string, string> $properties
     * @param list<string> $contacts
     */
    private function fakeCompany(array $properties, array $contacts = []): void
    {
        $this->fakeHubSpot($this->companyRoutes($properties, $contacts));
    }

    /**
     * @param array<string, string> $properties
     * @param list<string> $contacts
     * @return array<string, mixed>
     */
    private function companyRoutes(array $properties, array $contacts = []): array
    {
        return [
            'GET /crm/v3/objects/companies/31' => ['id' => '31', 'properties' => $properties],
            'GET /crm/v4/objects/companies/31/associations/contacts' => [
                'results' => array_map(fn (string $id): array => ['toObjectId' => (int) $id], $contacts),
            ],
        ];
    }
}
