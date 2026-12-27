<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\CodingJobAlreadyRunningException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\DispatchHarnessCodingTaskTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\SetUpHarnessCodingRepositoryTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\CreateAgentRunPlanAction;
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
