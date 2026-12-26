<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Jobs\RespondToMentionJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForTaskJob;
use Kanvas\NervousSystem\Project\Jobs\WakeWorkerForPlanJob;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;
use Tests\TestCase;

/** An agent that ends its turn with a question in a note, and its task still pending, is heard by whoever asked. */
final class AgentStoppedWithOpenWorkTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'intelligence', 'social'];

    private const string QUESTION = 'docs/pricing-2019.md does not exist. What is the right path?';

    /**
     * @return array<string, array{0: string}>
     */
    public static function turns(): array
    {
        return [
            'plan' => ['plan'],
            'plan comment' => ['worker'],
            'task' => ['task'],
            'mention' => ['mention'],
        ];
    }

    #[DataProvider('turns')]
    public function testATurnThatLeavesTheTaskPendingIsReported(string $turn): void
    {
        [$plan, $task] = $this->delegatedWork();
        $this->fakeJobs();

        $this->takeTurn($turn, $plan, $task);

        Bus::assertDispatchedTimes(ReportStuckPlanJob::class, 1);
    }

    public function testTheAgentThatAskedGetsTheWorkersOwnWords(): void
    {
        [$plan] = $this->delegatedWork();
        $this->note($plan, self::QUESTION);
        $this->fakeJobs();

        $this->report($plan);

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && $job->wakeAgent?->getId() === $plan->created_by_agent_id
                && $job->aboutPlan?->getId() === $plan->getId()
                && str_contains((string) $job->triggerMessage, self::QUESTION)
        );
    }

    /** A task's reply goes to the project's channel, where the plan's activity never shows it. */
    public function testATaskWorkersReplyReachesTheAgentThatAsked(): void
    {
        [, $task] = $this->delegatedWork();
        $this->fakeJobs();

        new WakeAgentForTaskJob($task)->handle();
        Bus::dispatched(ReportStuckPlanJob::class)->first()?->handle();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => str_contains((string) $job->triggerMessage, 'Hola Mundo')
        );
    }

    public function testWorkHandedOnBeforeTheReportNamesWhoHoldsItNow(): void
    {
        [$plan, $task] = $this->delegatedWork();
        $next = $this->agentNamed('Next ');
        $task->agent_id = $next->getId();
        $task->saveQuietly();
        $this->fakeJobs();

        $this->report($plan);

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => str_contains((string) $job->triggerMessage, 'worked by ' . $next->name)
        );
    }

    /** "Reassign it and reply NO_UPDATE" after "do not send it back again" would leave the person untold. */
    public function testTheReportsInstructionIsNotContradictedByTheGeneralOne(): void
    {
        [$plan] = $this->delegatedWork();
        $this->fakeJobs();

        $this->report($plan);

        $wake = Bus::dispatched(WakeAgentForProjectJob::class)->first();
        $prompt = new ReflectionMethod($wake, 'delegatedOutcomeMessage')->invoke($wake, $plan);

        $this->assertStringContainsString('has stopped', $prompt);
        $this->assertStringNotContainsString('If you can fix it by reassigning', $prompt);
    }

    /** The project manager can own the plan and hand one task to a specialist. */
    public function testATaskWorkersStopNamesTheWorkerNotThePlansOwner(): void
    {
        [$plan, $task] = $this->delegatedWork();
        $worker = $task->agent;
        $plan->agent_id = $plan->created_by_agent_id;
        $plan->saveQuietly();
        $this->fakeJobs();

        new WakeAgentForTaskJob($task)->handle();
        Bus::dispatched(ReportStuckPlanJob::class)->first()?->handle();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => str_contains((string) $job->triggerMessage, 'worked by ' . $worker->name)
        );
    }

    public function testAPlanWithNoTasksAtAllIsReportedToo(): void
    {
        [$plan, $task] = $this->delegatedWork();
        $task->update(['is_deleted' => 1]);

        $this->assertTrue($plan->refresh()->isIdle());
    }

    public function testADeletedPlanIsNotReported(): void
    {
        [$plan] = $this->delegatedWork();
        $plan->is_deleted = true;

        $this->assertFalse($plan->isIdle());
    }

    #[DataProvider('workThatIsNotIdle')]
    public function testWorkThatIsMovingOrOverIsNotReported(TaskStatusEnum $task, PlanStatusEnum $plan): void
    {
        [$delegated, $step] = $this->delegatedWork();
        $step->status = $task->value;
        $step->saveQuietly();
        $delegated->status = $plan->value;
        $delegated->saveQuietly();
        $this->fakeJobs();

        ReportStuckPlanJob::scheduleIfLeftIdle($delegated, $delegated->agent);

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    /**
     * @return array<string, array{0: TaskStatusEnum, 1: PlanStatusEnum}>
     */
    public static function workThatIsNotIdle(): array
    {
        return [
            'in progress' => [TaskStatusEnum::IN_PROGRESS, PlanStatusEnum::ACTIVE],
            'waiting on a job or a date' => [TaskStatusEnum::WAITING, PlanStatusEnum::ACTIVE],
            'finished' => [TaskStatusEnum::DONE, PlanStatusEnum::ACTIVE],
            'cancelled plan' => [TaskStatusEnum::PENDING, PlanStatusEnum::CANCELLED],
            'awaiting approval' => [TaskStatusEnum::PENDING, PlanStatusEnum::AWAITING_APPROVAL],
        ];
    }

    public function testWorkPickedUpBeforeTheReportSaysNothing(): void
    {
        [$plan, $task] = $this->delegatedWork();
        $task->status = TaskStatusEnum::IN_PROGRESS->value;
        $task->saveQuietly();
        $this->fakeJobs();

        $this->report($plan);

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    public function testAnAgentIsNotToldAboutAPlanItAskedItselfFor(): void
    {
        [$plan] = $this->delegatedWork();
        $plan->agent_id = $plan->created_by_agent_id;
        $plan->saveQuietly();
        $this->fakeJobs();

        ReportStuckPlanJob::scheduleIfLeftIdle($plan, $plan->refresh()->agent);

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    /** Sent back and stopped again: the last report says to go to the person, and then it ends. */
    public function testStoppingAgainAndAgainEndsWithThePerson(): void
    {
        [$plan] = $this->delegatedWork();
        $this->fakeJobs();

        foreach (range(1, 4) as $stop) {
            $this->report($plan);
        }

        $facts = Bus::dispatched(WakeAgentForProjectJob::class)
            ->map(fn (WakeAgentForProjectJob $job): string => (string) $job->triggerMessage);

        $this->assertCount(3, $facts);
        $this->assertStringNotContainsString('do not send it back again', $facts[1]);
        $this->assertStringContainsString('do not send it back again', $facts[2]);
    }

    private function report(Plan $plan): void
    {
        new ReportStuckPlanJob($plan, $plan->createdByAgent)->handle();
    }

    private function fakeJobs(): void
    {
        Bus::fake([ReportStuckPlanJob::class, WakeAgentForProjectJob::class]);
        Notification::fake();
    }

    private function takeTurn(string $turn, Plan $plan, Task $task): void
    {
        match ($turn) {
            'plan' => new WakeAgentForPlanJob($plan, WakeAgentForPlanJob::REASON_PLAN_ASSIGNED)->handle(),
            'worker' => new WakeWorkerForPlanJob($plan)->handle(),
            'task' => new WakeAgentForTaskJob($task)->handle(),
            'mention' => new RespondToMentionJob(
                $plan->agent,
                $this->note($plan, 'Any news?', $this->someoneElse()),
            )->handle(),
        };
    }

    private function note(Plan $plan, string $text, ?Users $author = null): Message
    {
        $message = new PostPlanActivityMessageAction($plan, $text, author: $author)->execute();
        $this->assertNotNull($message);

        return $message;
    }

    /**
     * @return array{0: Plan, 1: Task}
     */
    private function delegatedWork(): array
    {
        $user = $this->user();
        $pm = $this->agentNamed('PM ');
        $project = new CreateProjectAction(ProjectData::from(
            app(Apps::class),
            $user,
            $user->getCurrentCompany(),
            [
                'title' => 'Open work ' . fake()->unique()->lexify('?????'),
                'agent_id' => $pm->getId(),
            ],
        ))->execute();
        $worker = $this->agentNamed('Worker ');
        $worker->type->update(['handler' => SalesNeuronAgentStub::class]);

        $plan = Plan::create([
            'apps_id' => $project->apps_id,
            'companies_id' => $project->companies_id,
            'users_id' => $user->getId(),
            'project_id' => $project->getId(),
            'agent_id' => $worker->getId(),
            'created_by_agent_id' => $pm->getId(),
            'plan_type' => 'test',
            'title' => 'Fix the 2019 prices',
            'status' => PlanStatusEnum::DRAFT->value,
            'priority' => 0,
            'completion_pct' => 0,
            'wake_count' => 0,
        ]);
        $task = Task::create([
            'plan_id' => $plan->getId(),
            'apps_id' => $plan->apps_id,
            'companies_id' => $plan->companies_id,
            'agent_id' => $worker->getId(),
            'sequence' => 0,
            'title' => 'Update docs/pricing-2019.md',
            'status' => TaskStatusEnum::PENDING->value,
            'is_deleted' => 0,
        ]);

        return [$plan->refresh(), $task->refresh()];
    }

    private function agentNamed(string $prefix): Agent
    {
        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->user()->getCurrentCompany()->getId())
            ->create([
                'user_id' => $this->user()->getId(),
                'name' => $prefix . fake()->unique()->lexify('?????'),
                'is_active' => true,
            ]);
    }

    private function someoneElse(): Users
    {
        $user = Users::factory()->create();

        UsersAssociatedApps::updateOrCreate(
            [
                'users_id' => $user->getId(),
                'apps_id' => app(Apps::class)->getId(),
                'companies_id' => 0,
            ],
            [
                'identify_id' => (string) $user->getId(),
                'displayname' => 'other' . fake()->unique()->lexify('?????'),
                'password' => $user->password,
                'email' => $user->email,
                'user_active' => 1,
                'status' => 1,
            ],
        );

        return $user;
    }

    private function user(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }
}
