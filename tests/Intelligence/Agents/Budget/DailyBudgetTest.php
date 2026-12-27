<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Budget;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\HumanResources\Departments\Models\Department;
use Kanvas\HumanResources\Employees\Models\Employee;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Budget\Actions\WarnAboutDailyBudgetAction;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\BudgetLine;
use Kanvas\Intelligence\Agents\Budget\DataTransferObject\DailySpend;
use Kanvas\Intelligence\Agents\Budget\Enums\BudgetSettingEnum;
use Kanvas\Intelligence\Agents\Budget\Notifications\DailyBudgetNotification;
use Kanvas\Intelligence\Agents\Budget\Services\DailySpendService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Company\CompanyBrainAgent;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Reporting\GetAgentSpendTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Reporting\SetDailyBudgetTool;
use Kanvas\Intelligence\Services\KanvasConversationStore;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\GraphQL\HumanResources\HrTestSetup;
use Tests\TestCase;
use Tests\Traits\MakesEmployees;

final class DailyBudgetTest extends TestCase
{
    use DatabaseTransactions;
    use HrTestSetup;
    use MakesEmployees;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'hr', 'intelligence', 'social'];

    private Companies $company;
    private string $model;

    protected function setUp(): void
    {
        parent::setUp();

        // Noon, so nothing recorded here lands on another day; its own company, so nothing else is counted.
        Carbon::setTestNow(Carbon::parse('2026-11-18 17:00:00', 'UTC'));
        $this->company = Companies::factory()->create(['timezone' => 'America/New_York']);
        $this->model = 'budget-test-' . Str::lower(Str::random(12));
        DB::connection('intelligence')->table('model_pricing')->insert([
            'provider' => 'test',
            'model' => $this->model,
            'input_per_million' => 1,
            'output_per_million' => 1,
            'effective_from' => '2026-01-01',
            'source' => 'test',
            'is_deleted' => 0,
        ]);
    }

    public function testSpendIsSplitByAgentAndCountsForEveryDepartmentAbove(): void
    {
        $marketing = $this->department('Marketing', budget: 8);
        $video = $this->department('Video', parent: $marketing);
        $sofia = $this->agent('Sofia', $video);
        $loner = $this->agent('Loner');

        $this->turn($sofia, dollars: 3);
        $this->turn($loner, dollars: 2);

        $spend = $this->today();

        $this->assertEqualsWithDelta(5.0, $spend->company->spent, 0.001);
        $this->assertEqualsWithDelta(3.0, $this->line($spend, 'Marketing')->spent, 0.001);
        $this->assertEqualsWithDelta(3.0, $this->line($spend, 'Video')->spent, 0.001);
        $this->assertEqualsWithDelta(37.5, (float) $this->line($spend, 'Marketing')->percent(), 0.01);
        $this->assertSame(['Sofia', 'Loner'], array_column($spend->agents, 'name'));
        $this->assertSame(['Video', null], array_column($spend->agents, 'department'));
    }

    public function testTheDayIsTheCompanysOwn(): void
    {
        $agent = $this->agent('Night owl');

        // 04:59 UTC is still yesterday in New York; 05:01 is today.
        $this->turn($agent, dollars: 7, at: '2026-11-18 04:59:00');
        $this->turn($agent, dollars: 1, at: '2026-11-18 05:01:00');

        $this->assertEqualsWithDelta(1.0, $this->today()->company->spent, 0.001);
    }

    public function testCodingCountsWhenItIsPaidAndIsOnlyListedOnASubscription(): void
    {
        $agent = $this->agent('Omega');
        $this->codingJob($agent, cost: 4.5, source: 'company_byok');
        $this->codingJob($agent, cost: 0, source: AgentTaskSession::SUBSCRIPTION);

        $spend = $this->today();

        $this->assertEqualsWithDelta(4.5, $spend->company->spent, 0.001);
        $this->assertSame(1, $spend->jobsOnPlan);
    }

    public function testAModelWithoutAPriceIsNamed(): void
    {
        $this->turn($this->agent('Sofia'), dollars: 1, model: 'nobody-priced-this');

        $spend = $this->today();

        $this->assertSame(0.0, $spend->company->spent);
        $this->assertSame(['nobody-priced-this'], $spend->unpricedModels);
    }

    public function testAnUnpricedModelOfAPaidCodingJobIsNamed(): void
    {
        $agent = $this->agent('Omega');
        $this->codingJob($agent, cost: 0, source: 'company_byok', model: 'nobody-priced-this');
        $this->codingJob($agent, cost: 0, source: AgentTaskSession::SUBSCRIPTION, model: 'on-the-plan');

        $this->assertSame(['nobody-priced-this'], $this->today()->unpricedModels);
    }

    public function testSpendStillClimbsPastADeletedDepartment(): void
    {
        $marketing = $this->department('Marketing', budget: 8);
        $video = $this->department('Video', parent: $marketing);
        $this->turn($this->agent('Sofia', $this->department('Shorts', parent: $video)), dollars: 3);
        Department::query()->whereKey($video->getId())->update(['is_deleted' => 1]);

        $spend = $this->today();

        $this->assertEqualsWithDelta(3.0, $this->line($spend, 'Marketing')->spent, 0.001);
        $this->assertNotContains('Video', array_column($spend->departments, 'name'));
    }

    public function testAnAppKeyDoesNotAddOtherCompaniesSpend(): void
    {
        $other = $this->agent('Somebody else', companyId: Companies::factory()->create()->getId());
        $this->turn($other, dollars: 9);
        $this->turn($this->agent('Sofia'), dollars: 1);
        app()->instance(AppKey::class, AppKey::query()->firstOrFail());
        app()->forgetInstance(CompaniesBranches::class);

        try {
            $this->assertEqualsWithDelta(1.0, $this->today()->company->spent, 0.001);
        } finally {
            app()->forgetInstance(AppKey::class);
        }
    }

    public function testAnAgentDeletedTodayStillCounts(): void
    {
        $agent = $this->agent('Gone');
        $this->turn($agent, dollars: 2);
        $agent->delete();

        $this->assertEqualsWithDelta(2.0, $this->today()->company->spent, 0.001);
    }

    public function testAChatThatStartedYesterdayCountsWhatItSpentToday(): void
    {
        $agent = $this->agent('Sofia');
        $session = (string) Str::uuid();
        $log = fn (int $dollars) => app(KanvasConversationStore::class)->logTurn(
            userId: auth()->user()->getId(),
            sessionId: $session,
            agentClass: (string) $agent->uuid,
            userMessage: 'hi',
            assistantResponse: 'hello',
            agentId: $agent->getId(),
            usage: ['model' => $this->model, 'input_tokens' => $dollars * 1_000_000, 'output_tokens' => 0],
        );

        $this->travel(-1)->days();
        $log(5);
        $this->travel(1)->days();
        $log(1);

        $this->assertEqualsWithDelta(1.0, $this->today()->company->spent, 0.001);
    }

    public function testTheOwnerIsWarnedOncePerLevelAndAgainWhenTheBudgetIsRaised(): void
    {
        Notification::fake();
        $agent = $this->agent('Sofia');
        $this->company->set(BudgetSettingEnum::COMPANY_DAILY_BUDGET->value, 10);

        $this->turn($agent, dollars: 7);
        $this->assertSame(0, $this->warn());

        $this->turn($agent, dollars: 1);
        $this->assertSame(1, $this->warn());
        $this->assertSame(0, $this->warn());

        $this->turn($agent, dollars: 2);
        $this->assertSame(1, $this->warn());

        $this->company->set(BudgetSettingEnum::COMPANY_DAILY_BUDGET->value, 12);
        $this->assertSame(1, $this->warn());

        Notification::assertSentToTimes($this->company->user, DailyBudgetNotification::class, 3);
    }

    public function testADepartmentsManagerIsWarnedToo(): void
    {
        Notification::fake();
        $marketing = $this->department('Marketing', budget: 5);
        $manager = $this->makeUser();
        $marketing->manager_employee_id = $this->employee($manager)->getId();
        $marketing->saveOrFail();
        $this->turn($this->agent('Sofia', $marketing), dollars: 5);

        $this->assertSame(1, $this->warn());

        Notification::assertSentTo(
            [$this->company->user, $manager],
            DailyBudgetNotification::class,
            fn (DailyBudgetNotification $notification): bool => str_contains($notification->getEmailContent(), 'Marketing')
        );
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheCommandChecksWhoeverSetABudget(bool $onTheCompany): void
    {
        Notification::fake();
        $marketing = $this->department('Marketing', budget: $onTheCompany ? null : 1);
        $this->turn($this->agent('Sofia', $marketing), dollars: 2);

        if ($onTheCompany) {
            $this->company->set(BudgetSettingEnum::COMPANY_DAILY_BUDGET->value, 1);
        }

        $this->artisan('kanvas-intelligence:check-daily-budgets')
            ->expectsOutput(sprintf(
                'App %d, company %d: 1 warned',
                $this->hrApp()->getId(),
                $this->company->getId()
            ))
            ->assertSuccessful();
    }

    public function testOnlyAnAdministratorWhoIsThereChangesABudget(): void
    {
        $this->department('Marketing');
        $tool = fn (?Users $person): SetDailyBudgetTool => new SetDailyBudgetTool()
            ->withContext($this->hrApp(), $this->company, auth()->user())
            ->forRequestingUser($person);

        $this->assertFalse($tool(null)(amount: 25)['success']);
        $this->assertFalse($tool($this->makeEmployee())(amount: 25)['success']);
        $this->assertNull(app(DailySpendService::class)->companyBudget($this->company));

        $admin = auth()->user();
        $this->assertTrue($tool($admin)(amount: 25)['success']);
        $this->assertTrue($tool($admin)(amount: 8, department: 'Marketing')['success']);
        $this->assertFalse($tool($admin)(amount: 8, department: 'Nobody')['success']);
        $this->assertFalse($tool($admin)(amount: 0)['success']);
        $this->assertFalse($tool($admin)()['success']);

        $report = new GetAgentSpendTool()->withContext($this->hrApp(), $this->company, $admin)();
        $this->assertSame('$25.00', $report['company']['daily_budget']);
        $this->assertSame('$8.00', $report['departments'][0]['daily_budget']);

        $this->assertTrue($tool($admin)(remove: true)['success']);
        $this->assertNull(app(DailySpendService::class)->companyBudget($this->company));
        $this->assertDatabaseHas(
            'nervous_system_events',
            ['companies_id' => $this->company->getId(), 'event_type' => 'agents.budget.changed'],
            'intelligence',
        );
    }

    #[TestWith([ProjectManagerAgent::class])]
    #[TestWith([CompanyBrainAgent::class])]
    public function testAnAgentCannotChangeABudgetOnATurnNobodyStarted(string $handler): void
    {
        $this->company = auth()->user()->getCurrentCompany();
        $admin = $this->makeAdmin();
        $agent = $this->agent('Pinny');
        $agent->type->update(['handler' => $handler]);

        $amountAccepted = function (bool $unattended) use ($handler, $agent, $admin): bool {
            $instance = new $handler();
            $instance->setConfiguration(agent: $agent, user: $admin);
            $instance->setUnattendedTurn($unattended);
            $tools = new ReflectionMethod($instance, 'tools')->invoke($instance);

            return collect($tools)
                ->firstOrFail(fn (object $tool): bool => $tool instanceof SetDailyBudgetTool)(amount: 25)['success'];
        };

        $this->assertFalse($amountAccepted(true));
        $this->assertTrue($amountAccepted(false));
    }

    private function today(): DailySpend
    {
        return app(DailySpendService::class)->today($this->hrApp(), $this->company);
    }

    private function warn(): int
    {
        return new WarnAboutDailyBudgetAction($this->hrApp(), $this->company)->execute();
    }

    private function line(DailySpend $spend, string $name): BudgetLine
    {
        return collect($spend->departments)->firstOrFail(fn (BudgetLine $line): bool => $line->name === $name);
    }

    private function department(string $name, ?float $budget = null, ?Department $parent = null): Department
    {
        return Department::create([
            'apps_id' => $this->hrApp()->getId(),
            'companies_id' => $this->company->getId(),
            'name' => $name,
            'parent_id' => $parent?->getId(),
            'daily_budget' => $budget,
        ]);
    }

    private function agent(string $name, ?Department $department = null, ?int $companyId = null): Agent
    {
        $user = $this->makeUser();

        if ($department !== null) {
            $this->employee($user, $department);
        }

        return Agent::factory()
            ->withAppId($this->hrApp()->getId())
            ->withCompanyId($companyId ?? $this->company->getId())
            ->create([
                'name' => $name,
                'user_id' => $user->getId(),
                'agent_type_id' => AgentType::factory()->withAppId($this->hrApp()->getId())->create()->getId(),
            ]);
    }

    private function employee(Users $user, ?Department $department = null): Employee
    {
        return Employee::create([
            'apps_id' => $this->hrApp()->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $user->getId(),
            'people_id' => $this->makePeople($user)->getId(),
            'department_id' => $department?->getId(),
            'position_id' => $this->makePosition()->getId(),
            'hired_at' => '2026-01-01',
        ]);
    }

    private function turn(
        Agent $agent,
        float $dollars,
        ?string $at = null,
        ?string $model = null
    ): void {
        $conversation = AgentConversation::create([
            'id' => (string) Str::uuid(),
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'agent_id' => $agent->getId(),
            'user_id' => auth()->user()->getId(),
            'title' => 'budget fixture',
        ]);

        $message = new AgentConversationMessage([
            'id' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'agent' => (string) $agent->uuid,
            'role' => 'assistant',
            'content' => 'fixture',
            'attachments' => [],
            'steps' => [],
            'meta' => [],
            'usage' => [
                'model' => $model ?? $this->model,
                'input_tokens' => (int) ($dollars * 1_000_000),
                'output_tokens' => 0,
            ],
        ]);
        $message->created_at = $at ?? Carbon::now();
        $message->save();
    }

    private function codingJob(
        Agent $agent,
        float $cost,
        string $source,
        ?string $model = null
    ): void {
        AgentTaskSession::create([
            'apps_id' => $agent->apps_id,
            'companies_id' => $agent->companies_id,
            'agent_id' => $agent->getId(),
            'task_id' => 0,
            'harness' => 'opencode',
            'status' => 'completed',
            'credential_source' => $source,
            'model' => $model,
            'estimated_cost' => $cost,
            'started_at' => Carbon::now(),
        ]);
    }
}
