<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\NervousSystem\Plan\Actions\DeleteTaskAction;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForTaskJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\DelegatesWork;

/** The video step was started with its screenshot still being taken: it parked itself for two days. */
final class TaskStepOrderTest extends TestCase
{
    use DatabaseTransactions;
    use DelegatesWork;

    protected $connectionsToTransact = ['mysql', 'intelligence', 'social'];

    public function testAStepHandedOverEarlyWaitsAndStartsOnceTheOneBeforeItIsDone(): void
    {
        [$first, $second] = $this->steps(0, 1);

        new WakeAgentForTaskJob($second)->handle();

        $this->assertSame(TaskStatusEnum::PENDING->value, $second->refresh()->status);
        $this->assertNotNull($second->queued_at);
        $this->assertTrue($second->isHeldByEarlierSteps());

        $this->move($first, TaskStatusEnum::DONE);

        $this->assertNull($second->refresh()->queued_at);
        $this->assertStarted($second);
    }

    /**
     * @return array<string, array{0: TaskStatusEnum, 1: bool}>
     */
    public static function endings(): array
    {
        return [
            'skipped' => [TaskStatusEnum::SKIPPED, true],
            'blocked' => [TaskStatusEnum::BLOCKED, false],
        ];
    }

    #[DataProvider('endings')]
    public function testOnlyAStepThatIsOutOfTheWayStartsTheNext(TaskStatusEnum $ending, bool $starts): void
    {
        [$first, $second] = $this->steps(0, 1);
        new WakeAgentForTaskJob($second)->handle();

        $this->move($first, $ending);

        Bus::assertDispatchedTimes(WakeAgentForTaskJob::class, $starts ? 1 : 0);
    }

    /** The last step is often left without an agent; it still cannot move while the one before it is blocked. */
    public function testABlockedStepWithAnUnassignedOneBehindItWakesTheAgentThatAsked(): void
    {
        [$first, $second] = $this->steps(0, 1);
        $second->agent_id = null;
        $second->saveQuietly();

        $this->move($first, TaskStatusEnum::BLOCKED);
        $this->assertTrue($first->plan->refresh()->isStuck());

        Bus::assertDispatchedTimes(ReportStuckPlanJob::class, 1);
    }

    public function testAStepThatBecameReadyWhileThePlanWasBlockedStartsWhenItReopens(): void
    {
        [$first, $second] = $this->steps(0, 1);
        new WakeAgentForTaskJob($second)->handle();
        $plan = $first->plan;
        $plan->status = PlanStatusEnum::BLOCKED->value;
        $plan->saveQuietly();

        $this->move($first->refresh(), TaskStatusEnum::DONE);
        Bus::assertNotDispatched(WakeAgentForTaskJob::class);

        $plan->refresh();
        $plan->status = PlanStatusEnum::ACTIVE->value;
        $plan->saveOrFail();

        $this->assertStarted($second);
    }

    public function testADeletedStepLetsTheNextOneStart(): void
    {
        [$first, $second] = $this->steps(0, 1);
        new WakeAgentForTaskJob($second)->handle();

        new DeleteTaskAction($first)->execute();

        $this->assertStarted($second);
    }

    public function testEveryTaskOfTheNextStepStartsTogether(): void
    {
        [$first, $second, $third] = $this->steps(0, 1, 1);
        new WakeAgentForTaskJob($second)->handle();
        new WakeAgentForTaskJob($third)->handle();

        $this->move($first, TaskStatusEnum::DONE);

        Bus::assertDispatchedTimes(WakeAgentForTaskJob::class, 2);
    }

    /** A plan whose orchestrator starts its own steps would otherwise have them started twice. */
    public function testAStepNobodyHandedOverIsNotStarted(): void
    {
        [$first] = $this->steps(0, 1);

        $this->move($first, TaskStatusEnum::DONE);

        Bus::assertNotDispatched(WakeAgentForTaskJob::class);
    }

    /**
     * @return list<Task>
     */
    private function steps(int ...$sequences): array
    {
        [$plan, $task] = $this->delegatedWork();
        $steps = [];

        foreach ($sequences as $index => $sequence) {
            $steps[] = $index === 0 ? $task : Task::create([
                'plan_id' => $plan->getId(),
                'apps_id' => $plan->apps_id,
                'companies_id' => $plan->companies_id,
                'agent_id' => $task->agent_id,
                'sequence' => $sequence,
                'title' => "Step {$index}",
                'status' => TaskStatusEnum::PENDING->value,
                'is_deleted' => 0,
            ]);
        }

        Bus::fake();
        Notification::fake();

        return $steps;
    }

    private function move(Task $task, TaskStatusEnum $status): void
    {
        new UpdateTaskStatusAction(
            task: $task,
            newStatus: $status,
            blockedReason: $status === TaskStatusEnum::BLOCKED ? 'The page is down.' : null,
        )->execute();
    }

    private function assertStarted(Task $task): void
    {
        Bus::assertDispatchedTimes(WakeAgentForTaskJob::class, 1);
        Bus::assertDispatched(WakeAgentForTaskJob::class, fn (WakeAgentForTaskJob $job): bool => $job->task->is($task));
    }
}
