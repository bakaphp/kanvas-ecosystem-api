<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\DispatchHarnessCodingTaskTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ResumeParentTaskJob;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Models\TaskChildOutcome;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * An agent handed a whole plan starts its coding job from the plan's session, which names no task.
 */
class CodingJobFromAPlanTest extends TestCase
{
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
    }

    public function testTheJobBelongsToThePlansOnlyOpenTaskAndItsEndReachesThePlan(): void
    {
        $plan = $this->makePlan();
        $task = $this->makeTask($plan);

        $job = $this->start($plan);

        $task->refresh();
        $this->assertSame($task->getId(), $job->parent_task_id);
        $this->assertSame(TaskStatusEnum::WAITING->value, $task->status);
        $this->assertSame($plan->agent_id, $task->agent_id);
        $this->assertNotNull($task->started_at);

        new UpdateTaskStatusAction(
            task: $job,
            newStatus: TaskStatusEnum::DONE,
            result: ['worker_summary' => 'Opened the pull request.'],
            fromSync: true,
        )->execute();

        $outcome = TaskChildOutcome::query()->where('child_task_id', $job->getId())->sole();
        new ResumeParentTaskJob($outcome)->handle();

        $this->assertSame(TaskStatusEnum::IN_PROGRESS->value, $task->refresh()->status);
        Bus::assertDispatched(
            WakeAgentForPlanJob::class,
            fn (WakeAgentForPlanJob $wake): bool => $wake->plan->is($plan)
                && $wake->reason === WakeAgentForPlanJob::REASON_CHILD_OUTCOME
                && str_contains((string) $wake->userMessage, 'Opened the pull request.')
        );
    }

    /** Woken with the result, the Engineer has only its own tools to close the task and so reach who asked. */
    public function testTheEngineerClosesTheTaskWithItsOwnToolsAndTheProjectManagerIsWoken(): void
    {
        $manager = $this->makeAgent();
        $project = new CreateProjectAction(ProjectData::from(
            $manager->app,
            static::$cachedUser,
            $manager->company,
            ['title' => 'Docs', 'agent_id' => $manager->getId()],
        ))->execute();
        $plan = $this->makePlan(
            ['project_id' => $project->getId(), 'created_by_agent_id' => $manager->getId()],
            $this->engineer(),
        );
        $task = $this->makeTask($plan);

        $job = $this->start($plan);
        AgentTaskSession::query()->forTask($job->getId())->update(['status' => HarnessStatusEnum::COMPLETED->value]);

        new UpdateTaskStatusAction(
            task: $job,
            newStatus: TaskStatusEnum::DONE,
            fromSync: true,
        )->execute();
        Bus::assertNotDispatched(WakeAgentForProjectJob::class);

        $result = $this->ownTool($plan, 'update_nervous_system_task_status')(
            task_id: $task->getId(),
            status: 'done',
            result: 'Pull request opened.',
        );

        $this->assertSame(TaskStatusEnum::DONE->value, $result['status'] ?? null, (string) json_encode($result));
        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $wake): bool => $wake->project->is($project)
                && $wake->wakeAgent?->is($manager)
                && $wake->reportsOn?->is($plan)
        );
    }

    public function testWithSeveralOpenTasksTheAgentSaysWhichOne(): void
    {
        $plan = $this->makePlan();
        $first = $this->makeTask($plan);
        $second = $this->makeTask($plan, sequence: 1);

        $refused = $this->tool($plan)(task: 'Add the file');

        $this->assertFalse($refused['success']);
        $this->assertStringContainsString('#' . $first->getId(), $refused['error']);
        $this->assertStringContainsString('#' . $second->getId(), $refused['error']);
        $this->assertFalse(AgentTaskSession::query()->where('agent_id', $plan->agent_id)->exists());

        $this->assertSame($second->getId(), $this->start($plan, $second->getId())->parent_task_id);
        $this->assertSame(TaskStatusEnum::PENDING->value, $first->refresh()->status);
    }

    public function testATaskOfAnotherAgentOrPlanIsNotTaken(): void
    {
        $plan = $this->makePlan();
        $others = $this->makeTask($plan);
        $others->agent_id = $this->makeAgent()->getId();
        $others->saveOrFail();
        $this->makeTask($plan, sequence: 1);
        $elsewhere = $this->makeTask($this->makePlan());

        $this->assertFalse($this->tool($plan)(task: 'Add the file', for_task: $elsewhere->getId())['success']);
        $this->assertFalse($this->tool($plan)(task: 'Add the file', for_task: $others->getId())['success']);

        $this->start($plan);
        $this->assertSame(TaskStatusEnum::PENDING->value, $others->refresh()->status);
    }

    public function testANamedTaskThatIsAlreadyClosedIsRefused(): void
    {
        $plan = $this->makePlan();
        $closed = $this->makeTask($plan, TaskStatusEnum::DONE);

        $this->assertFalse($this->tool($plan)(task: 'Add the file', for_task: $closed->getId())['success']);
        $this->assertNull($this->start($plan)->parent_task_id);
    }

    public function testATaskClosedWhileTheJobStartsStaysClosed(): void
    {
        $plan = $this->makePlan();
        $task = $this->makeTask($plan);
        AgentTaskSession::created(
            fn () => Task::query()->whereKey($task->getId())->update(['status' => TaskStatusEnum::SKIPPED->value])
        );

        $this->start($plan);

        $this->assertSame(TaskStatusEnum::SKIPPED->value, $task->refresh()->status);
    }

    public function testAJobThatStartedIsReportedAsStartedWhenItsTaskCannotBeParked(): void
    {
        $plan = $this->makePlan();
        $task = $this->makeTask($plan);
        Task::updating(
            fn (Task $updating) => $updating->is($task) ? throw new RuntimeException('Lock wait timeout') : null
        );

        $this->assertSame($task->getId(), $this->start($plan)->parent_task_id);
        $this->assertSame(TaskStatusEnum::PENDING->value, $task->refresh()->status);
    }

    public function testAJobStartedFromACodingJobsOwnPlanIsNotItsChild(): void
    {
        $plan = $this->makePlan(['plan_type' => 'coding_job']);
        $task = $this->makeTask($plan, TaskStatusEnum::WAITING);

        $this->assertNull($this->start($plan)->parent_task_id);
        $this->assertSame(TaskStatusEnum::WAITING->value, $task->refresh()->status);
    }

    private function engineer(): Agent
    {
        $agent = $this->makeAgent();
        $agent->type->handler = SelfHostedProgrammingAgent::class;
        $agent->type->saveOrFail();

        return $agent->refresh();
    }

    private function ownTool(Plan $plan, string $name): object
    {
        $handler = new SelfHostedProgrammingAgent();
        $handler->setConfiguration($plan->agent, entity: $plan, user: static::$cachedUser);
        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);
        $tool = array_find($tools, fn (object $tool): bool => $tool->getName() === $name);

        $this->assertNotNull($tool, "The Engineer does not hold {$name}.");

        return $tool;
    }

    private function start(Plan $plan, ?int $forTask = null): Task
    {
        $result = $this->tool($plan)(task: 'Add the file', for_task: $forTask);

        $this->assertTrue($result['success'] ?? null, (string) json_encode($result));

        return Task::query()->whereKey($result['job_id'])->sole();
    }

    private function tool(Plan $plan): DispatchHarnessCodingTaskTool
    {
        return new DispatchHarnessCodingTaskTool(
            $plan->agent,
            Session::firstOrCreateForEntity($plan, create: ['agents_id' => $plan->agent_id])
        );
    }
}
