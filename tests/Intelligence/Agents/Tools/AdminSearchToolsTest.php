<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Actions\RegisterUsersAppAction;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Admin\AdminFindLeadsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Admin\AdminFindPeopleTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Admin\AdminFindUsersTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Admin\AdminSearchTool;
use Kanvas\Intelligence\Agents\Support\CrossCompanyReadLedger;
use Kanvas\NervousSystem\Capability\Actions\SetAgentToolAction;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use RuntimeException;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Connectors\Kernel\KernelToolHostStub;
use Tests\Intelligence\Agents\Concerns\BuildsCrossCompanyScopes;
use Tests\TestCase;

/**
 * An app owner finds anyone in the app through an internal agent, and nobody else does.
 *
 * Serial: the setting lives in Redis, shared by every process. No transaction: users and their app
 * memberships are written on different connections and the search reads them on one, so every name, email
 * and phone is unique per run instead.
 */
#[Group('serial')]
class AdminSearchToolsTest extends TestCase
{
    use BuildsCrossCompanyScopes;

    private const array TOOLS = [
        'users' => AdminFindUsersTool::class,
        'leads' => AdminFindLeadsTool::class,
        'people' => AdminFindPeopleTool::class,
    ];

    private Agent $agent;
    private string $token;

    /** @var list<array{Users, RolesEnums}> */
    private array $assignedRoles = [];
    private mixed $settingBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->human = Users::factory()->create();
        $this->assignRole($this->human, RolesEnums::OWNER);
        $this->agent = $this->agent($this->company(member: false), handler: SystemUserAgent::class);
        $this->token = 'adm' . bin2hex(random_bytes(6));

        $this->settingBefore = $this->kanvasApp->get(AgentRunConfigurationEnum::ADMIN_TOOLS->value);
        $this->turnAdminTools(1);
    }

    protected function tearDown(): void
    {
        $this->turnAdminTools($this->settingBefore);
        $this->inAppScope(function (): void {
            foreach ($this->assignedRoles as [$user, $role]) {
                $user->retract($role->value);
                Bouncer::refreshFor($user);
            }
        });

        parent::tearDown();
    }

    public function testAnOwnerFindsPeopleInEveryCompanyOfTheAppAndOnlyThisApp(): void
    {
        [$first, $second] = $this->foreignCompanies();
        $expected = [
            $this->person($first, $this->token)->getId() => $first->name,
            $this->person($second, $this->token)->getId() => $second->name,
        ];
        $otherApp = $this->person($second, $this->token);
        People::query()->whereKey($otherApp->getId())->update(['apps_id' => $this->otherAppId()]);

        $result = $this->bind(new AdminFindPeopleTool(), $this->human)($this->token);

        $this->assertSame(2, $result['count']);
        $this->assertFalse($result['truncated']);
        $this->assertEquals($expected, array_column($result['people'], 'tenant_company', 'person_id'));
        $this->assertEqualsCanonicalizing(
            [$first->getId(), $second->getId()],
            array_column($result['people'], 'tenant_company_id')
        );
    }

    public function testAnOwnerFindsLeadsByContactOrTitleInAnyStatusAndOnlyThisApp(): void
    {
        [$first, $second] = $this->foreignCompanies();
        $closed = LeadStatus::create([
            'name' => 'Closed ' . $this->token,
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => 0,
            'is_default' => 0,
        ]);
        $byContact = $this->lead($first, $this->person($first, $this->token), 'Some title');
        $byTitle = $this->lead(
            $second,
            $this->person($second, 'Someone'),
            'Deal ' . $this->token,
            $closed,
        );
        $otherApp = $this->lead($second, $this->person($second, 'Someone'), 'Deal ' . $this->token);
        Lead::query()->whereKey($otherApp->getId())->update(['apps_id' => $this->otherAppId()]);

        $result = $this->bind(new AdminFindLeadsTool(), $this->human)($this->token);

        $this->assertSame(2, $result['count']);
        $leads = array_column($result['leads'], null, 'lead_id');
        $this->assertSame($first->name, $leads[$byContact->getId()]['tenant_company']);
        $this->assertSame($second->name, $leads[$byTitle->getId()]['tenant_company']);
        $this->assertSame($closed->name, $leads[$byTitle->getId()]['status']);
        $this->assertFalse($leads[$byTitle->getId()]['is_open']);
    }

    public function testAnOwnerFindsUsersInEveryCompanyOfTheAppAndOnlyThisApp(): void
    {
        [$first, $second] = $this->foreignCompanies();
        $here = $this->userOf($first);
        $there = $this->userOf($second);
        Users::factory()->create(['firstname' => $this->token]);

        $result = $this->bind(new AdminFindUsersTool(), $this->human)($this->token);

        $this->assertSame(2, $result['count']);
        $users = array_column($result['users'], null, 'user_id');
        $this->assertSame($first->name, $users[$here->getId()]['companies'][0]['tenant_company']);
        $this->assertSame($second->name, $users[$there->getId()]['companies'][0]['tenant_company']);
        $this->assertArrayNotHasKey('password', $result['users'][0]);
    }

    public function testAUserOfTwoCompaniesComesBackOnceWithTheCompaniesOfThisAppOnly(): void
    {
        [$first, $second] = $this->foreignCompanies();
        $elsewhere = $this->company(member: false);
        $user = $this->userOf($first);
        $second->associateUserApp($user, $this->kanvasApp, 1);
        new RegisterUsersAppAction($user, $this->kanvasApp)->execute((string) $user->password);
        $elsewhere->associateUserApp($user, $this->kanvasApp, 1);
        UsersAssociatedApps::query()
            ->where('users_id', $user->getId())
            ->where('companies_id', $elsewhere->getId())
            ->update(['apps_id' => $this->otherAppId()]);

        $result = $this->bind(new AdminFindUsersTool(), $this->human)($user->email);

        $this->assertSame(1, $result['count']);
        $this->assertSame(2, $result['users'][0]['companies_count']);
        $this->assertEqualsCanonicalizing(
            [$first->getId(), $second->getId()],
            array_column($result['users'][0]['companies'], 'tenant_company_id')
        );
    }

    public function testAUserIsFoundByAPhoneTypedAnotherWay(): void
    {
        [$company] = $this->foreignCompanies();
        $user = $this->userOf($company);
        $lastDigits = (string) random_int(1000000, 9999999);
        Users::query()->whereKey($user->getId())->update(['cell_phone_number' => '809' . $lastDigits]);
        $typedPhone = '+1 (809) ' . substr($lastDigits, 0, 3) . '-' . substr($lastDigits, 3);

        $result = $this->bind(new AdminFindUsersTool(), $this->human)($typedPhone);

        $this->assertSame([$user->getId()], array_column($result['users'], 'user_id'));
    }

    public function testAUserIsFoundAndShownByTheEmailTheyHaveInThisApp(): void
    {
        [$company] = $this->foreignCompanies();
        $user = $this->userOf($company);
        $globalEmail = $user->email;
        $find = $this->bind(new AdminFindUsersTool(), $this->human);

        $this->assertSame([$globalEmail], array_column($find($globalEmail)['users'], 'email'));

        new RegisterUsersAppAction($user, $this->kanvasApp)->execute((string) $user->password);
        $appEmail = 'app-' . $this->token . '@kanvas.dev';
        $user->updateEmail($appEmail, $this->kanvasApp, onlyThisApp: true);

        $this->assertSame([$user->getId()], array_column($find($appEmail)['users'], 'user_id'));
        $this->assertSame([$appEmail], array_column($find($this->token)['users'], 'email'));
        $this->assertSame(0, $find($globalEmail)['count'], 'the email this app replaced');
    }

    public function testAUserOfManyCompaniesListsTenAndCountsThemAll(): void
    {
        $user = $this->userOf($this->company(member: false));

        for ($i = 0; $i < 10; $i++) {
            $this->company(member: false)->associateUserApp($user, $this->kanvasApp, 1);
        }

        $result = $this->bind(new AdminFindUsersTool(), $this->human)($user->email);

        $this->assertSame(11, $result['users'][0]['companies_count']);
        $this->assertCount(10, $result['users'][0]['companies']);
    }

    public function testPeopleAndLeadsAreFoundByExactEmailAndByAPhoneTypedAnotherWay(): void
    {
        [$company] = $this->foreignCompanies();
        $person = $this->person($company, 'Someone');
        $lead = $this->lead($company, $person, 'Some title');
        $email = $this->token . '@kanvas.dev';
        $lastDigits = (string) random_int(1000000, 9999999);
        $this->contact($person, ContactTypeEnum::EMAIL, $email);
        $phone = $this->contact($person, ContactTypeEnum::CELLPHONE, '809' . $lastDigits);
        $typedPhone = '+1 (809) ' . substr($lastDigits, 0, 3) . '-' . substr($lastDigits, 3);

        $findPeople = $this->bind(new AdminFindPeopleTool(), $this->human);
        $findLeads = $this->bind(new AdminFindLeadsTool(), $this->human);

        foreach ([strtoupper($email), $typedPhone] as $query) {
            $this->assertSame([$person->getId()], array_column($findPeople($query)['people'], 'person_id'), $query);
            $this->assertSame([$lead->getId()], array_column($findLeads($query)['leads'], 'lead_id'), $query);
        }

        $this->assertSame(0, $findPeople(substr($email, 1))['count'], 'an email must be complete');

        Contact::query()->whereKey($phone->getId())->update(['is_deleted' => 1]);
        $this->assertSame(0, $findPeople($typedPhone)['count'], 'a removed contact does not match');
    }

    public function testTheLimitSetsTruncated(): void
    {
        [$company] = $this->foreignCompanies();
        $this->person($company, $this->token);
        $this->person($company, $this->token);
        $tool = $this->bind(new AdminFindPeopleTool(), $this->human);

        $cut = $tool($this->token, 1);
        $this->assertSame(1, $cut['count']);
        $this->assertCount(1, $cut['people']);
        $this->assertTrue($cut['truncated']);

        $whole = $tool($this->token, 2);
        $this->assertSame(2, $whole['count']);
        $this->assertFalse($whole['truncated']);
    }

    public function testTheToolsRefuseWhenTheSettingIsOffOrUnset(): void
    {
        foreach ([0, null] as $setting) {
            $this->turnAdminTools($setting);

            $this->assertEveryToolRefuses('admin_tools_off', $this->human);
        }
    }

    public function testACompanyAdminWhoDoesNotOwnTheAppIsRefused(): void
    {
        $admin = Users::factory()->create();
        $this->assignRole($admin, RolesEnums::ADMIN);

        $this->assertTrue($this->inAppScope(fn (): bool => $admin->isAdmin()));
        $this->assertEveryToolRefuses('not_app_owner', $admin);
    }

    public function testNobodyAtTheKeyboardIsRefused(): void
    {
        $this->assertEveryToolRefuses('not_app_owner', null);
    }

    public function testTheAgentsOwnUserIsRefusedEvenAsAnOwner(): void
    {
        $this->assignRole($this->agent->user, RolesEnums::OWNER);

        $this->assertEveryToolRefuses('not_app_owner', $this->agent->user);
    }

    public function testAnOwnerIsRefusedWhenTheActingAgentIsUnknown(): void
    {
        $tool = new AdminFindPeopleTool()
            ->withContext($this->kanvasApp, $this->agent->company, $this->agent->user)
            ->forConversationHuman($this->human);

        $this->assertSame('not_app_owner', $tool($this->token)['reason']);
    }

    public function testAShortQueryIsRefused(): void
    {
        $this->assertEveryToolRefuses('query_too_short', $this->human, '  ab ');
    }

    public function testEveryCallIsLedgeredAsAWholeAppReadWithoutTheSearchText(): void
    {
        $tool = $this->bind(new AdminFindPeopleTool(), $this->human);
        $tool($this->token);
        $tool($this->token);

        $events = $this->ledgerEvents();
        $this->assertCount(2, $events);

        $event = $events->first();
        $this->assertSame($this->human->getId(), (int) $event->actor_id);
        $this->assertSame('admin_find_people', $event->payload['first_tool']);
        $this->assertTrue($event->payload['whole_app']);
        $this->assertStringNotContainsString($this->token, $event->toJson());
    }

    public function testOnlyAnInternalAgentIsHandedTheToolsAndOnlyWhileTheSettingIsOn(): void
    {
        $customerFacing = $this->agent($this->company(member: false), handler: SalesAgent::class);

        foreach (self::TOOLS as $handler) {
            $this->turnAdminTools(1);
            $this->assertInstanceOf($handler, $this->resolveFor($this->agent, $handler));
            $this->assertNull($this->resolveFor($customerFacing, $handler));

            $this->turnAdminTools(0);
            $this->assertNull($this->resolveFor($this->agent, $handler));
        }
    }

    public function testAGrantedAgentSearchesOnlyInTheOwnersOwnChat(): void
    {
        [$company] = $this->foreignCompanies();
        $person = $this->person($company, $this->token);
        $this->grant(AdminFindPeopleTool::class);
        $agentUser = $this->agent->user;

        $own = $this->toolOnATurn($this->human, $this->human)($this->token);
        $this->assertSame([$person->getId()], array_column($own['people'] ?? [], 'person_id'));

        $refused = [
            'unattended' => $this->toolOnATurn($this->human, $this->human, unattended: true),
            'a shared channel, whose session record is the channel' => $this->toolOnATurn($this->human, $person),
            'a mention on a record' => $this->toolOnATurn($agentUser, $person, mentionedBy: $this->human),
            'a mention on the owner\'s own record' => $this->toolOnATurn(
                $agentUser,
                $this->human,
                mentionedBy: $this->human,
            ),
            'a mention with no record' => $this->toolOnATurn($agentUser, $agentUser, mentionedBy: $this->human),
            'another person\'s chat' => $this->toolOnATurn($this->human, $agentUser),
        ];

        foreach ($refused as $where => $tool) {
            $this->assertSame('not_app_owner', $tool($this->token)['reason'] ?? null, $where);
        }
    }

    public function testAPersonShowsOnlyAnOrganizationOfThisApp(): void
    {
        [$company] = $this->foreignCompanies();
        $person = $this->person($company, $this->token);
        $organization = Organization::create([
            'apps_id' => $this->otherAppId(),
            'companies_id' => $company->getId(),
            'users_id' => $this->human->getId(),
            'name' => 'Org ' . $this->token,
        ]);
        $person->organizations()->attach($organization->getId(), ['created_at' => now()]);
        $tool = $this->bind(new AdminFindPeopleTool(), $this->human);
        $search = fn (): ?string => $tool($this->token)['people'][0]['organization'];

        $this->assertNull($search());

        Organization::query()->whereKey($organization->getId())->update(['apps_id' => $this->kanvasApp->getId()]);
        $this->assertSame($organization->name, $search());
    }

    public function testAFailedSearchIsReportedToTheModelAndNotThrown(): void
    {
        [$company] = $this->foreignCompanies();
        $this->person($company, $this->token);
        People::retrieved(fn () => throw new RuntimeException('crm down'));

        $result = $this->bind(new AdminFindPeopleTool(), $this->human)($this->token);

        $this->assertSame('error', $result['status']);
        $this->assertArrayNotHasKey('people', $result);
    }

    public function testNothingIsReadWhenTheSearchCannotBeAudited(): void
    {
        [$company] = $this->foreignCompanies();
        $this->person($company, $this->token);
        Event::creating(fn () => throw new RuntimeException('ledger down'));

        $result = $this->bind(new AdminFindPeopleTool(), $this->human)($this->token);

        $this->assertSame('audit_unavailable', $result['reason']);
        $this->assertArrayNotHasKey('people', $result);
    }

    /**
     * @param class-string $handler
     */
    private function grant(string $handler): void
    {
        $tool = Tool::query()
            ->where('handler', $handler)
            ->where('apps_id', 0)
            ->firstOrFail();

        new SetAgentToolAction(
            agent: $this->agent,
            tool: $tool,
            enabled: true,
            actor: $this->human,
        )->execute();
    }

    /**
     * The people tool as an agent's turn wires it. `$user` runs the turn and `$record` is its session's
     * record; a mention runs as the agent's own user and names the person apart.
     */
    private function toolOnATurn(
        Users $user,
        Model $record,
        bool $unattended = false,
        ?Users $mentionedBy = null,
    ): AdminFindPeopleTool {
        $handler = new SystemUserAgent();
        $handler->setConfiguration(agent: $this->agent, entity: $record, user: $user);
        $handler->setUnattendedTurn($unattended);
        $handler->setConversationHuman($mentionedBy);

        foreach (new ReflectionMethod($handler, 'tools')->invoke($handler) as $tool) {
            if ($tool instanceof AdminFindPeopleTool) {
                return $tool;
            }
        }

        $this->fail('The agent was not handed the people tool.');
    }

    private function assignRole(Users $user, RolesEnums $role): void
    {
        $this->assignedRoles[] = [$user, $role];
        $this->inAppScope(function () use ($user, $role): void {
            $user->assign($role->value);
            Bouncer::refreshFor($user);
        });
    }

    private function inAppScope(Closure $callback): mixed
    {
        return Bouncer::scope()->onceTo(RolesEnums::getScope($this->kanvasApp), $callback);
    }

    private function assertEveryToolRefuses(string $reason, ?Users $human, ?string $query = null): void
    {
        foreach (self::TOOLS as $rows => $handler) {
            $result = $this->bind(new $handler(), $human)($query ?? $this->token);

            $this->assertSame('refused', $result['status'], $handler);
            $this->assertSame($reason, $result['reason'], $handler);
            $this->assertArrayNotHasKey($rows, $result);
        }

        $this->assertCount(0, $this->ledgerEvents(), 'a refused search read nothing');
    }

    private function bind(AdminSearchTool $tool, ?Users $human): AdminSearchTool
    {
        return $tool->withContext(
            $this->kanvasApp,
            $this->agent->company,
            $this->agent->user,
            $this->agent,
        )->forConversationHuman($human);
    }

    /**
     * @param class-string $handler
     */
    private function resolveFor(Agent $agent, string $handler): ?object
    {
        $tool = new Tool();
        $tool->tool_type = ToolTypeEnum::SYSTEM->value;
        $tool->handler = $handler;

        return new KernelToolHostStub($agent)->resolve($tool);
    }

    private function turnAdminTools(mixed $value): void
    {
        $key = AgentRunConfigurationEnum::ADMIN_TOOLS->value;

        $value === null ? $this->kanvasApp->del($key) : $this->kanvasApp->set($key, $value);
    }

    /**
     * @return array{Companies, Companies} neither the agent's nor the owner's
     */
    private function foreignCompanies(): array
    {
        return [$this->company(member: false), $this->company(member: false)];
    }

    private function otherAppId(): int
    {
        return $this->kanvasApp->getId() + 1_000_000;
    }

    private function userOf(Companies $company): Users
    {
        $user = Users::factory()->create([
            'firstname' => $this->token,
            'email' => $this->token . '-' . uniqid() . '@kanvas.dev',
        ]);
        $company->associateUserApp($user, $this->kanvasApp, 1);

        return $user;
    }

    private function lead(
        Companies $company,
        People $person,
        string $title,
        ?LeadStatus $status = null,
    ): Lead {
        return Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($company->getId())
            ->withUserId($this->human->getId())
            ->withPeopleId($person->getId())
            ->create(array_filter([
                'title' => $title,
                'leads_owner_id' => $this->human->getId(),
                'leads_status_id' => $status?->getId(),
            ]));
    }

    private function contact(People $person, ContactTypeEnum $type, string $value): Contact
    {
        return $person->contacts()->create([
            'contacts_types_id' => $type->value,
            'value' => $value,
            'weight' => 0,
        ]);
    }

    /**
     * @return Collection<int, Event>
     */
    private function ledgerEvents(): Collection
    {
        return Event::query()
            ->where('event_type', CrossCompanyReadLedger::EVENT_TYPE)
            ->where('source_entity_id', $this->agent->getId())
            ->get();
    }
}
