<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCostEstimate;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryJobSizeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\ReportFactoryRunOverEstimateJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\FactoryCostService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\FactoryCostTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\StartFactoryTicketTool;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Override;
use Tests\TestCase;
use Tests\Traits\MakesFactoryProjects;
use Tests\Traits\MakesPlans;

/**
 * What an app's work on the factory Mac costs, counted from its runs: the spend priced when asked, a ticket's
 * estimate from the tickets of its size that landed, and the person told when a run passes twice it.
 */
final class FactoryCostTest extends TestCase
{
    use DatabaseTransactions;
    use MakesFactoryProjects;
    use MakesPlans;

    private const string MODEL = 'factorycost/flash-test';

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // $1 per million of each kind: a run's dollars read as its tokens in millions.
        DB::connection('intelligence')->table('model_pricing')->insert([
            'provider' => 'openrouter',
            'model' => self::MODEL,
            'input_per_million' => 1.0,
            'output_per_million' => 1.0,
            'cache_read_per_million' => 1.0,
            'cache_write_per_million' => null,
            'effective_from' => '2026-12-01',
            'effective_until' => null,
            'source' => 'openrouter',
            'is_deleted' => 0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /** A run from before the model had a rate is counted at its first rate, and other apps' runs never. */
    public function testAProjectsSpendIsItsOwnMacRunsPricedWhenAsked(): void
    {
        [$project, $builder] = $this->factoryProject();
        [$other] = $this->factoryProject();
        $ticket = $this->stage($project, 'Ticket 1: login (example-app)');
        $step = $this->step($ticket, $builder);
        $this->macRun($step, tokens: 1_000_000, ranOn: Carbon::create(2026, 11, 20));
        $this->macRun($step, tokens: 2_000_000);
        $elsewhere = $this->stage($other, 'Ticket 1: home (other-app)');
        $this->macRun($this->step($elsewhere, $builder), tokens: 9_000_000);

        $costs = new FactoryCostService();
        $spent = $costs->ofProject($project);

        $this->assertSame(2, $spent->runs);
        $this->assertEqualsWithDelta(3.0, $spent->usd, 0.0001);
        $this->assertSame('3.0M tokens · $3.00', $spent->line());
        $this->assertSame(
            [$ticket->getId()],
            array_map(fn (array $row): int => $row['stage']->getId(), $costs->byStage($project))
        );
    }

    /**
     * A ticket of a size is estimated from the landed tickets of that size: each step's first run, and the
     * retries after it as the buffer. A ticket still open is not a sample.
     */
    public function testAnEstimateIsTheMedianOfTheLandedTicketsOfItsSize(): void
    {
        [$project] = $this->factoryProject();
        $this->landedTicket($project, FactoryJobSizeEnum::M, ['design' => 1_000_000, 'build' => 2_000_000]);
        $this->landedTicket(
            $project,
            FactoryJobSizeEnum::M,
            ['design' => 3_000_000, 'build' => 4_000_000, 'retry' => 1_000_000]
        );
        $this->landedTicket($project, FactoryJobSizeEnum::M, ['design' => 5_000_000, 'build' => 6_000_000]);
        $open = $this->landedTicket($project, FactoryJobSizeEnum::M, ['design' => 90_000_000, 'build' => 90_000_000]);
        Task::query()->where('plan_id', $open->getId())->update(['status' => TaskStatusEnum::IN_PROGRESS->value]);

        $costs = new FactoryCostService();
        $medium = $costs->estimate($project, FactoryJobSizeEnum::M);
        $large = $costs->estimate($project, FactoryJobSizeEnum::L);
        $noScreens = $costs->estimate($project, FactoryJobSizeEnum::M, hasScreens: false);

        $this->assertInstanceOf(FactoryCostEstimate::class, $medium);
        $this->assertSame(3, $medium->samples);
        $this->assertFalse($medium->calibrated, 'three landed tickets are under the five a size needs');
        $this->assertFalse($medium->fromOtherSizes);
        $this->assertEqualsWithDelta(3.0, $medium->design->usd, 0.0001);
        $this->assertEqualsWithDelta(4.0, $medium->build->usd, 0.0001);
        $this->assertEqualsWithDelta(0.0, $medium->buffer->usd, 0.0001, 'the median ticket needed no retry');
        $this->assertSame(self::MODEL, $medium->model);
        $this->assertTrue($large?->fromOtherSizes);
        $this->assertEqualsWithDelta(0.0, (float) $noScreens?->design->usd, 0.0001);
    }

    public function testATicketStartedWithItsJobSizeKeepsItsEstimate(): void
    {
        Queue::fake();
        [$project] = $this->factoryProject();
        $this->landedTicket($project, FactoryJobSizeEnum::S, ['design' => 1_000_000, 'build' => 1_000_000]);

        $result = $this->ticketTool()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 7,
            short_name: 'settings',
            ticket: 'As a user I change my settings.',
            environment: 'dev',
            job_size: 's',
        );

        $this->assertTrue($result['success'], json_encode($result));
        $stored = Plan::query()->findOrFail($result['plan_id'])->input[FactoryCostService::PLAN_INPUT_KEY];
        $this->assertSame('S', $stored['job_size']);
        $this->assertEqualsWithDelta(2.0, $stored['estimate']['total_usd'], 0.0001);
    }

    public function testAJobSizeThatIsNoSizeStartsNothing(): void
    {
        [$project] = $this->factoryProject();

        $result = $this->ticketTool()(
            project_id: $project->getId(),
            repository: 'example-app',
            ticket_number: 1,
            short_name: 'login',
            ticket: 'As a user I sign in.',
            environment: 'dev',
            job_size: 'huge',
        );

        $this->assertFalse($result['success']);
        $this->assertSame(0, Plan::query()->where('project_id', $project->getId())->count());
    }

    /** Said once, where the work was asked for, and nothing stops the run. */
    public function testARunPastTwiceItsEstimateIsSaidOnce(): void
    {
        Bus::fake();
        [$project, $builder] = $this->factoryProject();
        $ticket = $this->stage($project, 'Ticket 2: home (example-app)');
        $ticket->input = [
            FactoryCostService::PLAN_INPUT_KEY => ['estimate' => ['build_usd' => 0.5, 'total_usd' => 0.5]],
        ];
        $ticket->saveQuietly();
        $step = $this->step($ticket, $builder);
        $within = $this->macRun($step, tokens: 900_000);
        $over = $this->macRun($step, tokens: 1_200_000);

        ReportFactoryRunOverEstimateJob::checkRun($within);
        ReportFactoryRunOverEstimateJob::checkRun($over);
        ReportFactoryRunOverEstimateJob::checkRun($over);

        Bus::assertDispatchedTimes(ReportFactoryRunOverEstimateJob::class, 1);
        Bus::assertDispatched(
            ReportFactoryRunOverEstimateJob::class,
            fn (ReportFactoryRunOverEstimateJob $job): bool => $job->runId === $over->getId()
                && str_contains($job->line, '$1.20 so far, more than twice its $0.50 estimate')
                && str_contains($job->line, 'It keeps running')
        );
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $over->fresh()?->status);
    }

    public function testTheCostToolGivesTheSpendNowAndTheProjectedTotal(): void
    {
        [$project] = $this->factoryProject();
        $this->landedTicket($project, FactoryJobSizeEnum::M, ['design' => 1_000_000, 'build' => 1_000_000]);

        $result = $this->costTool()(project_id: $project->getId(), job_sizes: 'M, m');

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEqualsWithDelta(2.0, $result['spent']['usd'], 0.0001);
        $this->assertSame(self::MODEL, $result['price']['model']);
        $this->assertEqualsWithDelta(4.0, $result['estimate']['usd'], 0.0001);
        $this->assertEqualsWithDelta(6.0, $result['projected_total_usd'], 0.0001);
        $this->assertCount(2, $result['estimate']['tickets']);
    }

    public function testTheReleaseListsEachTicketAgainstItsEstimate(): void
    {
        [$project, $builder] = $this->factoryProject();
        $ticket = $this->landedTicket($project, FactoryJobSizeEnum::M, ['design' => 1_000_000, 'build' => 1_000_000]);
        $ticket->input = [
            FactoryCostService::PLAN_INPUT_KEY => ['job_size' => 'M', 'estimate' => ['total_usd' => 1.5]],
        ];
        $ticket->saveQuietly();
        $fix = $this->stage($project, 'Fix: wrong title (example-app)');
        $this->macRun($this->step($fix, $builder), tokens: 500_000);

        $table = (string) new FactoryCostService()->releaseTable($project);

        $this->assertStringContainsString($ticket->title . ': 2.0M tokens · $2.00 (estimate $1.50)', $table);
        $this->assertStringContainsString(
            'Other work on the Mac (kickoff, fixes, runs, questions): 500.0K tokens · $0.50',
            $table
        );
        $this->assertStringContainsString('Total: 2.5M tokens · $2.50', $table);
    }

    /** The person hears what a landed ticket cost in the same message that says it landed. */
    public function testALandedTicketsWakeCarriesItsCost(): void
    {
        Bus::fake();
        [$project, $builder] = $this->factoryProject();
        $ticket = $this->stage($project, 'Ticket 3: profile (example-app)');
        $ticket->update(['agent_id' => $builder->getId()]);
        $ticket->input = [
            FactoryCostService::PLAN_INPUT_KEY => ['job_size' => 'S', 'estimate' => ['total_usd' => 0.25]],
        ];
        $ticket->saveQuietly();
        $step = $this->step($ticket, $builder, TaskStatusEnum::IN_PROGRESS);
        $step->update(['description' => 'Land it with `git push origin HEAD:factory/integration`.']);
        $this->macRun($step, tokens: 300_000);

        new UpdateTaskStatusAction($step->fresh(), TaskStatusEnum::DONE)->execute();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => str_contains(
                (string) $job->triggerMessage,
                'Its runs on the factory Mac cost 300.0K tokens · $0.30 (estimate $0.25)'
            )
        );
    }

    /**
     * @param array{design: int, build: int, retry?: int} $tokens each step's first run, and one retry of the logic
     */
    private function landedTicket(Project $project, FactoryJobSizeEnum $size, array $tokens): Plan
    {
        $ticket = $this->stage($project, 'Ticket ' . random_int(100, 99999) . ': screen (example-app)');
        FactoryCostService::record($ticket, $size, null);
        $this->macRun(
            $this->step($ticket, FactoryProjectSettingEnum::designerFor($project)),
            tokens: $tokens['design']
        );
        $build = $this->step($ticket, FactoryProjectSettingEnum::builderFor($project));
        $this->macRun($build, tokens: $tokens['build']);

        if (($tokens['retry'] ?? 0) > 0) {
            $this->macRun($build, tokens: $tokens['retry']);
        }

        return $ticket;
    }

    private function stage(Project $project, string $title): Plan
    {
        return $this->makePlan(['project_id' => $project->getId(), 'title' => $title], $this->orchestrator);
    }

    private function step(Plan $stage, ?Agent $agent, TaskStatusEnum $status = TaskStatusEnum::DONE): Task
    {
        $step = $this->makeTask($stage, $status);
        $step->update(['agent_id' => $agent?->getId()]);

        return $step;
    }

    /**
     * A run the way the factory makes one, by the step's agent: a task on a "Factory run" plan, a child of the
     * step it works.
     */
    private function macRun(Task $step, int $tokens, ?Carbon $ranOn = null): AgentTaskSession
    {
        $agent = $step->agent;
        $runPlan = $this->makePlan(
            ['project_id' => $step->plan->project_id, 'title' => 'Factory run (example-app): ' . $step->title],
            $agent
        );
        $runTask = $this->makeTask($runPlan, TaskStatusEnum::IN_PROGRESS);
        $runTask->update(['agent_id' => $agent->getId(), 'parent_task_id' => $step->getId()]);

        $session = new AgentTaskSession();
        $session->apps_id = $runPlan->apps_id;
        $session->companies_id = $runPlan->companies_id;
        $session->users_id = static::$cachedUser->getId();
        $session->agent_id = $agent->getId();
        $session->plan_id = $runPlan->getId();
        $session->task_id = $runTask->getId();
        $session->chat_session_id = random_int(900000, 999999);
        $session->harness = HarnessEnum::OPENCODE->value;
        $session->status = HarnessStatusEnum::RUNNING->value;
        $session->provider = 'kanvas-openrouter';
        $session->model = self::MODEL;
        $session->input_tokens = (int) ($tokens / 2);
        $session->output_tokens = 0;
        $session->cache_read_tokens = $tokens - (int) ($tokens / 2);
        $session->saveOrFail();

        if ($ranOn !== null) {
            $session->created_at = $ranOn;
            $session->saveOrFail();
        }

        return $session;
    }

    private function ticketTool(): StartFactoryTicketTool
    {
        $user = static::$cachedUser;

        return new StartFactoryTicketTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $this->orchestrator,
        );
    }

    private function costTool(): FactoryCostTool
    {
        $user = static::$cachedUser;

        return new FactoryCostTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);
    }
}
