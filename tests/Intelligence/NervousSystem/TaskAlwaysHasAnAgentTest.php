<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\UpdateNervousSystemTaskStatusTool;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ResumeParentTaskJob;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Models\TaskChildOutcome;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

/**
 * Work in progress always belongs to an agent. A task with none is reached by no wake, no answer and no
 * nudge: a PM's question to the factory was answered and sat unread, its task in progress for good.
 */
class TaskAlwaysHasAnAgentTest extends TestCase
{
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'intelligence', 'social'];

    public function testTheAgentThatStartsATaskNobodyHoldsTakesIt(): void
    {
        $pm = $this->makeAgent();
        $task = $this->makeTask($this->planWithNoAgent($pm));

        new UpdateTaskStatusAction(task: $task, newStatus: TaskStatusEnum::IN_PROGRESS, worker: $pm)->execute();

        $this->assertSame($pm->getId(), (int) $task->refresh()->agent_id);
    }

    public function testWithNobodyActingThePlansAgentTakesIt(): void
    {
        $plan = $this->makePlan();
        $task = $this->makeTask($plan);

        new UpdateTaskStatusAction(task: $task, newStatus: TaskStatusEnum::IN_PROGRESS)->execute();

        $this->assertSame((int) $plan->agent_id, (int) $task->refresh()->agent_id);
    }

    public function testATaskNobodyCanHoldIsNotStarted(): void
    {
        $task = $this->makeTask($this->planWithNoAgent($this->makeAgent()));

        try {
            new UpdateTaskStatusAction(task: $task, newStatus: TaskStatusEnum::IN_PROGRESS)->execute();
            $this->fail('A task with no agent was started.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has no agent', $e->getMessage());
        }

        $task->refresh();
        $this->assertSame(TaskStatusEnum::PENDING->value, $task->status);
        $this->assertNull($task->agent_id);
    }

    public function testThePmMovingATaskToInProgressHoldsIt(): void
    {
        $pm = $this->makeAgent();
        $task = $this->makeTask($this->planWithNoAgent($pm));

        $result = $this->statusTool($pm)(task_id: $task->getId(), status: 'in_progress');

        $this->assertSame($pm->getId(), (int) ($result['agent_id'] ?? 0));
        $this->assertSame($pm->getId(), (int) $task->refresh()->agent_id);
    }

    public function testAnAnswerToTheTaskAPmHoldsWakesThePmOnItsProject(): void
    {
        Bus::fake();
        $pm = $this->makeAgent();
        $plan = $this->planWithNoAgent($pm, $this->projectOf($pm)->getId());
        $parent = $this->makeTask($plan);
        new UpdateTaskStatusAction(task: $parent, newStatus: TaskStatusEnum::IN_PROGRESS, worker: $pm)->execute();
        $question = $this->questionUnder($parent->refresh(), $this->makeAgent());

        new UpdateTaskStatusAction(
            task: $question,
            newStatus: TaskStatusEnum::DONE,
            result: ['worker_summary' => 'The app is a private health-records timeline.'],
        )->execute();
        new ResumeParentTaskJob($this->outcomeOf($question))->handle();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_CHILD_OUTCOME
                && $job->wakeAgent?->getId() === $pm->getId()
                && $job->aboutPlan?->getId() === $plan->getId()
                && str_contains((string) $job->triggerMessage, 'private health-records timeline'),
        );
        Bus::assertNotDispatched(WakeAgentForPlanJob::class);
        Bus::assertNotDispatched(RunTaskWorkerJob::class);
    }

    public function testAnAnswerWithNobodyToHandItToIsRecordedAsAnError(): void
    {
        Bus::fake();
        $plan = $this->planWithNoAgent(null);
        $parent = $this->makeTask($plan, TaskStatusEnum::IN_PROGRESS);
        $question = $this->questionUnder($parent, $this->makeAgent());

        new UpdateTaskStatusAction(task: $question, newStatus: TaskStatusEnum::DONE)->execute();
        new ResumeParentTaskJob($this->outcomeOf($question))->handle();

        $this->assertDatabaseHas(
            'nervous_system_events',
            [
                'source_entity_type' => Task::class,
                'source_entity_id' => $parent->getId(),
                'event_type' => 'plan.task.child_outcome_undeliverable',
            ],
            'intelligence',
        );
        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
        Bus::assertNotDispatched(WakeAgentForPlanJob::class);
    }

    private function outcomeOf(Task $child): TaskChildOutcome
    {
        return TaskChildOutcome::query()->where('child_task_id', $child->getId())->sole();
    }

    private function planWithNoAgent(?Agent $creator, ?int $projectId = null): Plan
    {
        return $this->makePlan([
            'agent_id' => null,
            'created_by_agent_id' => $creator?->getId(),
            'project_id' => $projectId,
            'plan_type' => 'project_work',
        ]);
    }

    private function projectOf(Agent $pm): Project
    {
        return new CreateProjectAction(ProjectData::from(
            app(Apps::class),
            static::$cachedUser,
            static::$cachedUser->getCurrentCompany(),
            ['title' => 'Agent rule ' . fake()->unique()->lexify('?????'), 'agent_id' => $pm->getId()],
        ))->execute();
    }

    private function questionUnder(Task $parent, Agent $reader): Task
    {
        return Task::create([
            'plan_id' => $parent->plan_id,
            'parent_task_id' => $parent->getId(),
            'parent_revision' => (int) $parent->revision,
            'agent_id' => $reader->getId(),
            'apps_id' => $parent->apps_id,
            'companies_id' => $parent->companies_id,
            'sequence' => 0,
            'title' => 'Read example-app: what does it do?',
            'status' => TaskStatusEnum::IN_PROGRESS->value,
            'current_attempt_id' => Str::uuid()->toString(),
            'is_deleted' => 0,
        ]);
    }

    private function statusTool(Agent $agent): UpdateNervousSystemTaskStatusTool
    {
        return new UpdateNervousSystemTaskStatusTool()->withContext(
            app(Apps::class),
            static::$cachedUser->getCurrentCompany(),
            static::$cachedUser,
            $agent,
        );
    }
}
