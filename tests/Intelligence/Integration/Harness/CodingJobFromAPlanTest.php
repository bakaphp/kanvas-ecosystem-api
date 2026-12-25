<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\DispatchHarnessCodingTaskTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ResumeParentTaskJob;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Models\TaskChildOutcome;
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
