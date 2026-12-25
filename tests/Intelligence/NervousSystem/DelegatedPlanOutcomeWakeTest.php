<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Bus;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Plan\Actions\ApprovePlanAction;
use Kanvas\NervousSystem\Plan\Actions\UpdatePlanAction;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\DataTransferObject\Plan as PlanData;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Actions\CreateProjectAction;
use Kanvas\NervousSystem\Project\DataTransferObject\Project as ProjectData;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;
use Tests\TestCase;

/**
 * The delegation loop, closed at the plan level — see WakeProjectManagerOnPlanOutcomeListener for
 * why the task-level wake cannot cover it.
 */
final class DelegatedPlanOutcomeWakeTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'intelligence', 'social'];

    public function testFinishingADelegatedPlanWakesTheProjectManager(): void
    {
        Bus::fake();

        [$project, $plan] = $this->delegatedPlan();

        $this->complete($plan, PlanStatusEnum::DONE);

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->project->getId() === $project->getId()
                && $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && str_contains((string) $job->triggerMessage, (string) $plan->getId())
        );
    }

    /** A worker that gave up is the case a PM most needs to hear about. */
    public function testBlockingADelegatedPlanWakesTheProjectManager(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();

        $this->complete($plan, PlanStatusEnum::BLOCKED);

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
        );
    }

    /**
     * A terminal plan is re-saved as files land and verification runs. Each save carries the same
     * status, and waking on every one of them burns a PM turn per write.
     */
    public function testASecondSaveOnAnAlreadyTerminalPlanDoesNotWakeAgain(): void
    {
        [, $plan] = $this->delegatedPlan();
        $this->complete($plan, PlanStatusEnum::DONE);

        Bus::fake();
        $this->complete($plan->refresh(), PlanStatusEnum::DONE);

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    /** A PM finishing its own plan already knows; waking it there bounces its work back at it. */
    public function testAPlanThePmWorkedItselfDoesNotWakeIt(): void
    {
        Bus::fake();

        $project = $this->project();
        $plan = $this->planFor($project, $project->pmAgent);

        $this->complete($plan, PlanStatusEnum::DONE);

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    public function testAnInProgressPlanDoesNotWakeAnyone(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();

        $this->complete($plan, PlanStatusEnum::ACTIVE);

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    /**
     * A rejection is broadcast as REJECTED, which every other listener filters out. If this one
     * drops it too, turning a plan down cancels the work and tells nobody.
     */
    public function testRejectingAPlanWakesTheAgentThatAskedForIt(): void
    {
        Bus::fake();

        $project = $this->project();
        $plan = $this->planFor($project, $this->worker());
        $plan->created_by_agent_id = $project->pmAgent?->getId();
        $plan->status = PlanStatusEnum::AWAITING_APPROVAL->value;
        $plan->saveQuietly();

        new ApprovePlanAction($plan->refresh(), $this->user(), approved: false, reviewOutcome: 'Out of scope.')->execute();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && $job->wakeAgent?->getId() === $project->pmAgent?->getId()
                && str_contains((string) $job->triggerMessage, 'REJECTED')
        );
    }

    /**
     * The creator is the agent that delegated, which stops being the project's PM the moment the
     * project changes hands. Asserted through handle(), not the dispatch — a job that accepts the
     * creator and then re-derives pmAgent anyway still passes a Bus::fake assertion.
     */
    public function testTheCreatorIsWokenNotTheProjectsCurrentPm(): void
    {
        $project = $this->project();
        $creator = $this->agentNamed('Creator ');
        $creator->type->update(['handler' => SalesNeuronAgentStub::class]);

        new WakeAgentForProjectJob(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'Plan 1 is now done.',
            wakeAgent: $creator->refresh(),
        )->handle();

        $invoked = Event::query()
            ->where('source_entity_type', Project::class)
            ->where('source_entity_id', $project->getId())
            ->where('event_type', 'project.agent.invoked')
            ->latest('id')
            ->first();

        $this->assertNotNull($invoked, 'the wake never ran');
        $this->assertSame($creator->getId(), $invoked->payload['agent_id']);
        $this->assertNotSame($project->pmAgent?->getId(), $invoked->payload['agent_id']);
    }

    /** A non-PM wake must not inherit the PM's thread and answer out of its history. */
    public function testANonPmWakeGetsItsOwnSession(): void
    {
        $project = $this->project();
        $creator = $this->agentNamed('Creator ');
        $creator->type->update(['handler' => SalesNeuronAgentStub::class]);
        $project->pmAgent?->type->update(['handler' => SalesNeuronAgentStub::class]);

        new WakeAgentForProjectJob($project, WakeAgentForProjectJob::REASON_HEARTBEAT, 'x')->handle();
        new WakeAgentForProjectJob(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'x',
            wakeAgent: $creator->refresh(),
        )->handle();

        $sessions = Session::query()
            ->where('entity_namespace', Project::class)
            ->where('entity_id', $project->getId())
            ->pluck('agents_id');

        $this->assertCount(2, $sessions);
        $this->assertContains($creator->getId(), $sessions->all());
    }

    /** No creator recorded is the pre-existing case: the project's PM stays the right answer. */
    public function testAPlanWithNoRecordedCreatorStillWakesTheProjectPm(): void
    {
        Bus::fake();

        [$project, $plan] = $this->delegatedPlan();

        $this->complete($plan, PlanStatusEnum::DONE);

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->wakeAgent?->getId() === $project->pmAgent?->getId()
        );
    }

    /**
     * A worker that marks its last task done and stops there leaves the plan open, and its own
     * finish is skipped as self-notification — so nobody told the agent that asked, or the person.
     */
    public function testTheLastTaskFinishingOnAnOpenPlanWakesWhoeverAskedForIt(): void
    {
        Bus::fake();

        [$project, $plan] = $this->delegatedPlan();

        new UpdateTaskStatusAction($this->taskOn($plan), TaskStatusEnum::DONE)->execute();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && $job->wakeAgent?->getId() === $project->pmAgent?->getId()
                && $job->reportsOn?->getId() === $plan->getId()
                && str_contains((string) $job->triggerMessage, 'Every task on plan ' . $plan->getId())
        );
    }

    /**
     * A worker records its result as a sync, which is how a factory run finishes: a delegated check came
     * back done and nobody told the agent that asked for it, because the wake skipped every sync.
     */
    public function testAWorkerFinishingTheLastTaskAsASyncStillWakesWhoeverAskedForIt(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();

        new UpdateTaskStatusAction($this->taskOn($plan), TaskStatusEnum::DONE, fromSync: true)->execute();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reportsOn?->getId() === $plan->getId()
        );
    }

    /** A question the step delegated, left blocked, is the step's business; the plan's own steps are done. */
    public function testABlockedSubQuestionDoesNotKeepAFinishedPlanFromReporting(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $step = $this->taskOn($plan);
        $question = $this->taskOn($plan);
        $question->update(['parent_task_id' => $step->getId(), 'status' => TaskStatusEnum::BLOCKED->value]);

        new UpdateTaskStatusAction($step, TaskStatusEnum::DONE)->execute();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reportsOn?->getId() === $plan->getId()
        );
    }

    public function testATaskThatLeavesWorkOnThePlanWakesNobody(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $first = $this->taskOn($plan);
        $this->taskOn($plan);

        new UpdateTaskStatusAction($first, TaskStatusEnum::DONE)->execute();

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    /** The creator closing the plan it was just told about is not news to it. */
    public function testClosingAPlanWhoseFinishWasReportedDoesNotWakeTheCreatorAgain(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        new UpdateTaskStatusAction($this->taskOn($plan), TaskStatusEnum::DONE)->execute();

        $this->complete($plan->refresh(), PlanStatusEnum::DONE);

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
    }

    /**
     * Only the agent that asked for the plan answers in the person's conversation, so only its wake may
     * hold back the done alert there. With no creator recorded the project's PM is woken, and the person
     * heard nothing at all.
     */
    public function testOnlyTheCreatorsWakeHoldsBackTheDoneAlertInTheConversation(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        new UpdateTaskStatusAction($this->taskOn($plan), TaskStatusEnum::DONE)->execute();

        $this->assertTrue($plan->finishWasReported());
        $this->assertFalse($plan->answerIsComing());

        [$project, $asked] = $this->delegatedPlan();
        $asked->created_by_agent_id = $project->pmAgent?->getId();
        $asked->saveQuietly();
        new UpdateTaskStatusAction($this->taskOn($asked->refresh()), TaskStatusEnum::DONE)->execute();

        $this->assertTrue($asked->answerIsComing());
    }

    /**
     * The done alert in the person's conversation is held back for this wake's answer. Dropped on a busy
     * project like any other automated wake, nothing would ever say the plan finished.
     */
    public function testAWakeReportingAFinishedPlanWaitsForTheProjectLockInsteadOfBeingDropped(): void
    {
        [$project, $plan] = $this->delegatedPlan();

        $reporting = new WakeAgentForProjectJob(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'Every task is finished.',
            reportsOn: $plan,
        );
        $plain = new WakeAgentForProjectJob($project, WakeAgentForProjectJob::REASON_PLAN_OUTCOME, 'The plan is done.');

        $this->assertSame(15, $this->projectLockOf($reporting)->releaseAfter);
        $this->assertSame(41, $reporting->tries);
        $this->assertNull($this->projectLockOf($plain)->releaseAfter);
        $this->assertSame(6, $plain->tries);
    }

    public function testAnAbandonedReportingWakeLetsTheDoneAlertAndTheClosingWakeThrough(): void
    {
        [$project, $plan] = $this->delegatedPlan();
        $plan->rememberFinishWasReported();
        $plan->rememberAnswerIsComing();

        new WakeAgentForProjectJob(
            $project,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'Every task is finished.',
            reportsOn: $plan,
        )->failed(new RuntimeException('never won the lock'));

        $this->assertFalse($plan->answerIsComing());
        $this->assertFalse($plan->finishWasReported());
    }

    private function projectLockOf(WakeAgentForProjectJob $job): WithoutOverlapping
    {
        foreach ($job->middleware() as $middleware) {
            if ($middleware instanceof WithoutOverlapping) {
                return $middleware;
            }
        }

        $this->fail('WakeAgentForProjectJob is missing its WithoutOverlapping middleware.');
    }

    /** A plan the worker blocks is still news, after its last task was reported or not. */
    public function testBlockingAPlanWhoseFinishWasReportedStillWakesTheCreator(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        new UpdateTaskStatusAction($this->taskOn($plan), TaskStatusEnum::DONE)->execute();

        $this->complete($plan->refresh(), PlanStatusEnum::BLOCKED);

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 2);
    }

    /** The plan's own status never changes here, so no plan outcome is ever broadcast. */
    public function testATaskBlockedOnAnOpenPlanWakesWhoeverAskedForIt(): void
    {
        Bus::fake();

        [$project, $plan] = $this->delegatedPlan();
        $task = $this->taskOn($plan);
        $this->block($task);

        $this->stuckReport()->handle();

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_PLAN_OUTCOME
                && $job->wakeAgent?->getId() === $project->pmAgent?->getId()
                && $job->aboutPlan?->getId() === $plan->getId()
                && str_contains((string) $job->triggerMessage, 'The shell refused the command.')
        );
    }

    public function testAStuckPlansReportDoesNotGrowWithThePlan(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $tasks = array_map(fn (): Task => $this->taskOn($plan), range(1, 7));
        array_walk($tasks, fn (Task $task) => $this->block($task, reason: str_repeat('long ', 400)));

        $this->stuckReport()->handle();

        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => substr_count((string) $job->triggerMessage, '- Task ') === 5
                && mb_strlen((string) $job->triggerMessage) < 4000
        );
    }

    /** Workers record their result as a sync, a block included. */
    public function testABlockRecordedAsASyncIsReportedToo(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $this->block($this->taskOn($plan), fromSync: true);

        Bus::assertDispatchedTimes(ReportStuckPlanJob::class, 1);
    }

    public function testABlockedTaskBesideWorkThatCanMoveIsNotAStuckPlan(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $this->taskOn($plan);
        $this->block($this->taskOn($plan));

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    /** Factory work holds the steps after it, so a pending step behind a blocked one will never start. */
    public function testAStepHeldBehindBlockedFactoryWorkLeavesThePlanStuck(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $factory = $this->worker();
        $factory->set(CodingChatSettingEnum::MODE->value, 1);

        $build = $this->taskOn($plan);
        $build->agent_id = $factory->getId();
        $build->saveQuietly();

        $review = $this->taskOn($plan);
        $review->sequence = 1;
        $review->status = TaskStatusEnum::PENDING->value;
        $review->saveQuietly();

        $this->block($build->refresh());

        Bus::assertDispatchedTimes(ReportStuckPlanJob::class, 1);
    }

    /** A step worked in Kanvas is not held by another one, so it can still start. */
    public function testAPendingStepBehindABlockedKanvasStepCanStillMove(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $next = $this->taskOn($plan);
        $next->sequence = 1;
        $next->status = TaskStatusEnum::PENDING->value;
        $next->saveQuietly();

        $this->block($this->taskOn($plan));

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    /** The block came first and was not news while other work went on; the last of that work makes it news. */
    public function testTheLastMovableTaskFinishingLeavesAnEarlierBlockToReport(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $last = $this->taskOn($plan);
        $this->block($this->taskOn($plan));

        new UpdateTaskStatusAction($last, TaskStatusEnum::DONE)->execute();

        Bus::assertDispatchedTimes(ReportStuckPlanJob::class, 1);
    }

    /** A worker usually blocks the plan right after its task, and that block already wakes the creator. */
    public function testAPlanBlockedRightAfterItsTaskIsReportedOnce(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $this->block($this->taskOn($plan));
        $this->complete($plan->refresh(), PlanStatusEnum::BLOCKED);

        $this->stuckReport()->handle();

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
    }

    public function testABlockClearedBeforeTheReportSaysNothing(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $task = $this->taskOn($plan);
        $this->block($task);
        new UpdateTaskStatusAction($task->refresh(), TaskStatusEnum::IN_PROGRESS)->execute();

        $this->stuckReport()->handle();

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    public function testAnAgentIsNotToldItsOwnPlanIsStuck(): void
    {
        Bus::fake();

        $project = $this->project();
        $this->block($this->taskOn($this->planFor($project, $project->pmAgent)));

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    /** `WakeAgentForPlanJob` already hands a factory agent's blocked task to whoever asked for the plan. */
    public function testAFactoryAgentsBlockIsNotReportedASecondTime(): void
    {
        Bus::fake();

        [, $plan] = $this->delegatedPlan();
        $plan->agent->set(CodingChatSettingEnum::MODE->value, 1);
        $this->block($this->taskOn($plan));

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    private function block(
        Task $task,
        bool $fromSync = false,
        string $reason = 'The shell refused the command.',
    ): void {
        new UpdateTaskStatusAction(
            task: $task,
            newStatus: TaskStatusEnum::BLOCKED,
            blockedReason: $reason,
            fromSync: $fromSync,
        )->execute();
    }

    private function stuckReport(): ReportStuckPlanJob
    {
        $job = Bus::dispatched(ReportStuckPlanJob::class)->first();
        $this->assertInstanceOf(ReportStuckPlanJob::class, $job, 'nobody was going to be told the plan is stuck');

        return $job;
    }

    /**
     * @return array{0: Project, 1: Plan}
     */
    private function delegatedPlan(): array
    {
        $project = $this->project();

        return [$project, $this->planFor($project, $this->worker())];
    }

    private function taskOn(Plan $plan): Task
    {
        return Task::create([
            'plan_id' => $plan->getId(),
            'apps_id' => $plan->apps_id,
            'companies_id' => $plan->companies_id,
            'agent_id' => $plan->agent_id,
            'sequence' => 0,
            'title' => 'Research ' . fake()->unique()->lexify('?????'),
            'status' => TaskStatusEnum::IN_PROGRESS->value,
            'is_deleted' => 0,
        ]);
    }

    private function complete(Plan $plan, PlanStatusEnum $status): void
    {
        new UpdatePlanAction(
            $plan,
            PlanData::forUpdate(
                $plan,
                $this->app(),
                $this->user()->getCurrentCompany(),
                ['status' => $status->value],
            ),
        )->execute();
    }

    private function project(): Project
    {
        return new CreateProjectAction(ProjectData::from(
            $this->app(),
            $this->user(),
            $this->user()->getCurrentCompany(),
            [
                'title' => 'Outcome ' . fake()->unique()->lexify('?????'),
                'agent_id' => $this->pm()->getId(),
            ],
        ))->execute();
    }

    private function planFor(Project $project, ?Agent $agent): Plan
    {
        return Plan::create([
            'apps_id' => $this->app()->getId(),
            'companies_id' => $this->user()->getCurrentCompany()->getId(),
            'users_id' => $this->user()->getId(),
            'project_id' => $project->getId(),
            'agent_id' => $agent?->getId(),
            'plan_type' => 'test',
            'title' => 'Delegated ' . fake()->unique()->lexify('?????'),
            'status' => PlanStatusEnum::ACTIVE->value,
            'priority' => 0,
            'completion_pct' => 0,
            'wake_count' => 0,
        ]);
    }

    private function pm(): Agent
    {
        return $this->agentNamed('PM ');
    }

    private function worker(): Agent
    {
        return $this->agentNamed('Worker ');
    }

    private function agentNamed(string $prefix): Agent
    {
        return Agent::factory()
            ->withAppId($this->app()->getId())
            ->withCompanyId($this->user()->getCurrentCompany()->getId())
            ->create([
                'user_id' => $this->user()->getId(),
                'name' => $prefix . fake()->unique()->lexify('?????'),
                'is_active' => true,
            ]);
    }

    private function app(): Apps
    {
        return app(Apps::class);
    }

    private function user(): Users
    {
        /** @var Users $user */
        $user = auth()->user();

        return $user;
    }
}
