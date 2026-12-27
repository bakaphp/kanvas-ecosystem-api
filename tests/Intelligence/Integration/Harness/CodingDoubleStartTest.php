<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RetryHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CodingJobAlreadyRunningException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\DispatchHarnessCodingTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\SetUpHarnessCodingRepositoryTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\GetNervousSystemTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\ReadNervousSystemPlanActivityTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\CreateAgentRunPlanAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Task;
use PHPUnit\Framework\Attributes\Group;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesHarnessAgents;
use Tests\TestCase;

/**
 * Serial because it writes app and company settings, which every paratest process shares.
 */
#[Group('serial')]
class CodingDoubleStartTest extends TestCase
{
    use CreatesHarnessAgents;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string REPO = 'acme/api';
    private const string OTHER_REPO = 'acme/console';

    private mixed $endpoint = null;
    private mixed $limit = null;
    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        [$app, $company, $user] = $this->context();
        $this->endpoint = $app->get(ConfigurationEnum::STATIC_ENDPOINT->value);
        $this->limit = $company->get(ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value);
        $app->del(ConfigurationEnum::STATIC_ENDPOINT->value);
        $company->set(ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value, 50);

        $this->agent = $this->makeAgent($app, $company, $user);
        $this->agent->set(AgentCustomFieldEnum::ALLOWED_REPOS->value, json_encode(array_map(
            static fn (string $repo): array => ['slug' => $repo, 'url' => 'https://github.com/' . $repo . '.git'],
            [self::REPO, self::OTHER_REPO],
        )));
    }

    protected function tearDown(): void
    {
        [$app, $company] = $this->context();
        $settings = [
            [$app, ConfigurationEnum::STATIC_ENDPOINT->value, $this->endpoint],
            [$company, ConfigurationEnum::MAX_CONCURRENT_SESSIONS->value, $this->limit],
        ];

        foreach ($settings as [$holder, $key, $value]) {
            $value === null ? $holder->del($key) : $holder->set($key, $value);
        }

        parent::tearDown();
    }

    public function testASecondJobForTheSameTaskAndRepositoryIsRefused(): void
    {
        $task = $this->task();
        $first = $this->start($task);

        try {
            $this->start($task);
            $this->fail('The same work was started twice.');
        } catch (CodingJobAlreadyRunningException $e) {
            $this->assertSame($first->getId(), $e->jobId);
        }

        $this->assertSame(1, $this->jobs());
    }

    public function testATaskWaitsWhileTheJobItStartedRuns(): void
    {
        $task = $this->task();
        $this->start($task);

        $this->assertSame(TaskStatusEnum::WAITING->value, $task->refresh()->status);
    }

    public function testOneTaskMayWorkInTwoRepositoriesAtOnce(): void
    {
        $task = $this->task();
        $this->start($task);
        $this->start($task, self::OTHER_REPO);

        $this->assertSame(2, $this->jobs());
    }

    public function testTwoTasksMayWorkInOneRepositoryAtOnce(): void
    {
        $this->start($this->task());
        $this->start($this->task());

        $this->assertSame(2, $this->jobs());
    }

    public function testTheTaskCanBeStartedAgainOnceItsJobEnded(): void
    {
        $task = $this->task();
        $this->end($this->start($task));
        $this->start($task);

        $this->assertSame(2, $this->jobs());
    }

    public function testASetupRunsAloneOnItsRepository(): void
    {
        $this->start(setup: true);

        foreach ([true, false] as $setup) {
            try {
                $this->start($this->task(), setup: $setup);
                $this->fail('A job was started beside the setup.');
            } catch (CodingJobAlreadyRunningException) {
            }
        }

        $this->start($this->task(), self::OTHER_REPO);
        $this->assertSame(2, $this->jobs());
    }

    public function testASetupIsNotStartedBesideARunningJob(): void
    {
        $this->start($this->task());

        $this->expectException(CodingJobAlreadyRunningException::class);
        $this->start(setup: true);
    }

    public function testTwoJobsCannotContinueOneBranch(): void
    {
        $previous = $this->end($this->start());
        $previous->branch = 'agent/325';
        $previous->saveOrFail();

        $this->start(continues: $previous);

        $this->expectException(CodingJobAlreadyRunningException::class);
        $this->start(continues: $previous);
    }

    public function testTheAgentIsPointedAtTheRunningJobInsteadOfToldItFailed(): void
    {
        $job = $this->start(setup: true);
        $results = [
            new SetUpHarnessCodingRepositoryTool($this->agent)(self::REPO),
            new DispatchHarnessCodingTaskTool($this->agent)('Fix it', self::REPO),
        ];

        foreach ($results as $result) {
            $this->assertSame('noop', $result['outcome']);
            $this->assertSame($job->getId(), $result['job_id']);
            $this->assertArrayNotHasKey('error', $result);
        }
    }

    public function testTheSameRepositoryNamedTwoWaysIsStillOneJob(): void
    {
        $this->agent->set(AgentCustomFieldEnum::ALLOWED_REPOS->value, json_encode([
            ['slug' => 'api', 'url' => 'https://github.com/' . self::REPO . '.git'],
        ]));
        $task = $this->task();
        $this->start($task, 'api');

        $this->expectException(CodingJobAlreadyRunningException::class);
        $this->start($task);
    }

    public function testARetryWaitsItsTurnBehindASetup(): void
    {
        $failed = $this->end($this->start($this->task()));
        $this->start(setup: true);

        $this->expectException(CodingJobAlreadyRunningException::class);
        new RetryHarnessSessionAction($failed)->execute();
    }

    public function testARetryRunsWhenNothingIsInItsWay(): void
    {
        $failed = $this->end($this->start($this->task()));

        $retry = new RetryHarnessSessionAction($failed)->execute();

        $this->assertSame($failed->getId(), $retry->retry_of_session_id);
        $this->assertTrue($retry->isLive());
    }

    public function testWhoeverFollowsTheTaskSeesItsRunningJob(): void
    {
        $this->freezeTime();
        $task = $this->task();
        $this->end($this->start($task));
        $running = $this->start($task);
        $session = AgentTaskSession::query()->forTask($running->getId())->firstOrFail();
        $session->status = HarnessStatusEnum::RUNNING->value;
        $session->started_at = now()->subMinutes(6);
        $session->last_message_at = now()->subMinutes(2)->getTimestampMs();
        $session->saveOrFail();

        $onTask = $this->read(new GetNervousSystemTaskTool(), $task->getId())['coding_jobs'];
        $onPlan = $this->read(new ReadNervousSystemPlanActivityTool(), $task->plan_id)['tasks'][0]['coding_jobs'];

        $this->assertSame($onTask, $onPlan);
        $this->assertCount(1, $onTask, 'The finished job is not news while another one runs.');
        $this->assertSame($running->getId(), $onTask[0]['job_id']);
        $this->assertSame('running', $onTask[0]['status']);
        $this->assertSame(6, $onTask[0]['elapsed_minutes']);
        $this->assertSame(2, $onTask[0]['minutes_since_agent_activity']);
        $this->assertSame(self::REPO, $onTask[0]['repository']);
    }

    public function testTheLastJobStaysVisibleOnceItEnded(): void
    {
        $task = $this->task();
        $this->assertSame([], $this->read(new GetNervousSystemTaskTool(), $task->getId())['coding_jobs']);

        $session = $this->end($this->start($task));
        $session->status = HarnessStatusEnum::FAILED->value;
        $session->error_message = 'The machine went away.';
        $session->saveOrFail();

        [$job] = $this->read(new GetNervousSystemTaskTool(), $task->getId())['coding_jobs'];

        $this->assertSame('failed', $job['status']);
        $this->assertSame('The machine went away.', $job['error']);
        $this->assertArrayNotHasKey('minutes_since_agent_activity', $job);
        $this->assertArrayNotHasKey('elapsed_minutes', $job, 'Nothing recorded when it ended.');
    }

    /**
     * @return array<string, mixed>
     */
    private function read(GetNervousSystemTaskTool|ReadNervousSystemPlanActivityTool $tool, int $id): array
    {
        [$app, $company, $user] = $this->context();

        return $tool->withContext($app, $company, $user)($id);
    }

    private function start(
        ?Task $for = null,
        string $repository = self::REPO,
        bool $setup = false,
        ?AgentTaskSession $continues = null
    ): Task {
        return new DispatchHarnessTaskAction(
            agent: $this->agent,
            task: 'Fix it',
            repoSlug: $repository,
            session: $for === null
                ? null
                : Session::firstOrCreateForEntity($for, create: ['agents_id' => $this->agent->getId()]),
            continues: $continues,
            setup: $setup,
        )->execute();
    }

    private function task(): Task
    {
        return new CreateAgentRunPlanAction(
            agent: $this->agent,
            brief: 'Ship the change',
            planType: 'test',
        )->execute();
    }

    private function end(Task $job): AgentTaskSession
    {
        $session = AgentTaskSession::query()->forTask($job->getId())->firstOrFail();
        $session->status = HarnessStatusEnum::COMPLETED->value;
        $session->saveOrFail();

        return $session;
    }

    private function jobs(): int
    {
        return AgentTaskSession::query()->where('agent_id', $this->agent->getId())->count();
    }
}
