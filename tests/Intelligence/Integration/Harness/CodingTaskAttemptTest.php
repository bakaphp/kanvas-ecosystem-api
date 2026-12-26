<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\CodingTaskAttempt;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\SystemUserAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\UpdateNervousSystemTaskStatusTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\CreateAgentRunPlanAction;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\Users\Models\Users;
use Override;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

class CodingTaskAttemptTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function testARepositoryTaskNobodyTriedCannotBeBlocked(): void
    {
        $task = $this->engineerTask();

        $result = $this->block($task);

        $this->assertFalse($result['success'] ?? null, (string) json_encode($result));
        $this->assertStringContainsString('has not started a coding job', $result['error']);
        $this->assertSame(TaskStatusEnum::PENDING->value, $task->refresh()->status);
    }

    public function testAFailedJobOfTheTaskLetsItBeBlocked(): void
    {
        $task = $this->engineerTask();
        $this->jobFor($task->agent, $task);

        $this->assertSame(TaskStatusEnum::BLOCKED->value, $this->block($task)['status'] ?? null);
    }

    public function testAJobAskedForInAChatCounts(): void
    {
        $task = $this->engineerTask();
        $this->jobFor($task->agent);

        $this->assertNull(CodingTaskAttempt::missingReason($task));
    }

    public function testAJobOfAnotherTaskDoesNotCount(): void
    {
        $task = $this->engineerTask();
        $other = $this->makeTask($task->plan);
        $this->jobFor($task->agent, $other);

        $this->assertNotNull(CodingTaskAttempt::missingReason($task));
    }

    public function testAJobFromBeforeTheTaskWasReopenedDoesNotCount(): void
    {
        $task = $this->engineerTask();
        $this->jobFor($task->agent, $task);
        $this->block($task);

        $this->travel(5)->minutes();
        new UpdateTaskStatusAction(task: $task->refresh(), newStatus: TaskStatusEnum::PENDING)->execute();
        $this->assertNotNull(CodingTaskAttempt::missingReason($task->refresh()));

        $this->travel(1)->minutes();
        $this->jobFor($task->agent, $task);
        $this->assertNull(CodingTaskAttempt::missingReason($task));
    }

    public function testAJobKanvasRefusedToStartCountsForItsOwnTaskOnly(): void
    {
        $task = $this->engineerTask();
        $other = $this->engineerTask($task->agent);

        try {
            new DispatchHarnessTaskAction(
                agent: $task->agent,
                task: '',
                session: Session::firstOrCreateForEntity($task, create: ['agents_id' => $task->agent_id]),
            )->execute();
            $this->fail('An empty brief was dispatched.');
        } catch (ValidationException) {
            $this->assertNull(CodingTaskAttempt::missingReason($task));
            $this->assertNotNull(CodingTaskAttempt::missingReason($other));
        }
    }

    /** The worker found nothing to code, so no job will ever be tried and the agent that asked decides. */
    public function testTheAgentThatAskedCanBlockItOnceTheWorkerReportedBack(): void
    {
        $task = $this->engineerTask();
        $asker = $this->askedBy($task);

        $this->assertFalse($this->block($task, $asker)['success'] ?? null, 'nothing was reported yet');

        new ReportStuckPlanJob($task->plan, $asker)->handle();

        $this->assertFalse($this->block($task, $task->agent)['success'] ?? null, 'its worker still has to try');
        $this->assertFalse($this->block($task, $this->makeAgent())['success'] ?? null, 'nobody else decides');
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $this->block($task, $asker)['status'] ?? null);
    }

    public function testAReportFromBeforeTheTaskWasSentBackDoesNotCount(): void
    {
        $task = $this->engineerTask();
        $asker = $this->askedBy($task);
        new ReportStuckPlanJob($task->plan, $asker)->handle();
        $this->block($task, $asker);

        $this->travel(5)->minutes();
        new UpdateTaskStatusAction(task: $task->refresh(), newStatus: TaskStatusEnum::PENDING)->execute();

        $this->assertNotNull(CodingTaskAttempt::missingReason($task->refresh(), $asker));
    }

    public function testOtherAgentsAndTasksWithNoRepositoryAreLeftAlone(): void
    {
        $noRepository = $this->engineerTask(text: 'Write the weekly summary.');
        $notAnEngineer = $this->engineerTask();
        $notAnEngineer->agent->type->update(['handler' => SystemUserAgent::class]);

        $this->assertNull(CodingTaskAttempt::missingReason($noRepository));
        $this->assertNull(CodingTaskAttempt::missingReason($notAnEngineer->refresh()));
    }

    public function testAWorkerThatGivesUpUntriedIsAskedOnceMoreAndTheReasonSaysNothingRan(): void
    {
        $task = $this->engineerTask();
        $job = $this->worker($task, ['BLOCKED: shell is denied.', 'BLOCKED: shell is denied.']);

        $job->handle();

        $this->assertCount(2, $job->asked);
        $this->assertStringContainsString('not_tried=1', $job->asked[1]);
        $this->assertSame([true, false], $job->fallbacks, 'a dead provider on the second ask must not close the task');
        $task->refresh();
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $task->status);
        $this->assertStringContainsString('has not started a coding job', (string) $task->blocked_reason);
        $this->assertStringContainsString('shell is denied', (string) $task->blocked_reason);
    }

    public function testAWorkerThatStartsTheJobWhenAskedAgainWaitsOnIt(): void
    {
        $task = $this->engineerTask();
        $job = $this->worker(
            $task,
            ['BLOCKED: shell is denied.', 'Started the job.'],
            onSecondAsk: fn () => $this->jobFor($task->agent, $task),
        );

        $job->handle();

        $this->assertSame(TaskStatusEnum::WAITING->value, $task->refresh()->status);
    }

    public function testAWorkerWhoseJobFailedIsNotAskedAgain(): void
    {
        $task = $this->engineerTask();
        $run = $this->jobFor($task->agent, $task);
        $run->status = TaskStatusEnum::BLOCKED->value;
        $run->saveQuietly();
        $job = $this->worker($task, ['BLOCKED: the job failed.']);

        $job->handle();

        $this->assertCount(1, $job->asked);
        $this->assertSame('BLOCKED: the job failed.', $task->refresh()->blocked_reason);
    }

    private function engineerTask(?Agent $agent = null, string $text = "Repo: acme/example-app\n\nUpdate it."): Task
    {
        $agent ??= $this->makeAgent();
        $agent->type->update(['handler' => SelfHostedProgrammingAgent::class]);

        $task = $this->makeTask($this->makePlan([], $agent));
        $task->agent_id = $agent->getId();
        $task->description = $text;
        $task->saveOrFail();

        return $task->refresh();
    }

    private function askedBy(Task $task): Agent
    {
        $asker = $this->makeAgent();
        $project = new CreateProjectAction(ProjectData::from(
            app(Apps::class),
            static::$cachedUser,
            static::$cachedUser->getCurrentCompany(),
            [
                'title' => 'Docs ' . fake()->unique()->lexify('?????'),
                'agent_id' => $asker->getId(),
            ],
        ))->execute();
        $task->plan->project_id = $project->getId();
        $task->plan->created_by_agent_id = $asker->getId();
        $task->plan->saveQuietly();
        $task->plan->refresh();

        return $asker;
    }

    private function jobFor(Agent $agent, ?Task $parent = null): Task
    {
        $run = new CreateAgentRunPlanAction(
            agent: $agent,
            brief: 'Update it',
            planType: DispatchHarnessTaskAction::PLAN_TYPE,
            parentTask: $parent,
        )->execute();

        $this->createTaskSession(HarnessStatusEnum::FAILED, [
            'task_id' => $run->getId(),
            'plan_id' => $run->plan_id,
            'companies_id' => $run->companies_id,
            'agent_id' => $agent->getId(),
        ]);

        return $run;
    }

    /**
     * @return array<string, mixed>
     */
    private function block(Task $task, ?Agent $by = null): array
    {
        $user = static::$cachedUser;

        return new UpdateNervousSystemTaskStatusTool()->withContext(
            app(Apps::class),
            $user->getCurrentCompany(),
            $user,
            $by,
        )(task_id: $task->getId(), status: 'blocked', blocked_reason: 'Permission denied: shell');
    }

    /**
     * @param list<string> $replies
     */
    private function worker(Task $task, array $replies, ?callable $onSecondAsk = null): RunTaskWorkerJob
    {
        $job = new class ($task) extends RunTaskWorkerJob {
            /** @var list<string> */
            public array $asked = [];

            /** @var list<bool> */
            public array $fallbacks = [];

            /** @var list<string> */
            public array $replies = [];

            /** @var callable|null */
            public $onSecondAsk = null;

            #[Override]
            protected function ask(
                Agent $agent,
                Users $owner,
                string $message,
                bool $fallbackOnFailure = true
            ): string {
                $this->asked[] = $message;
                $this->fallbacks[] = $fallbackOnFailure;

                if (count($this->asked) === 2 && $this->onSecondAsk !== null) {
                    ($this->onSecondAsk)();
                }

                return $this->replies[count($this->asked) - 1];
            }
        };
        $job->replies = $replies;
        $job->onSecondAsk = $onSecondAsk;

        return $job;
    }
}
