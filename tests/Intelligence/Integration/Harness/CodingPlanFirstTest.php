<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\PushSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\ApprovedCodingPlan;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Coding\SelfHostedProgrammingAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\ApproveHarnessCodingPlanTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\ContinueHarnessCodingJobTool;
use Kanvas\NervousSystem\Plan\Actions\ApprovePlanAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use ReflectionMethod;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\TestCase;

/**
 * An Engineer agrees a change with the person before writing it: a plan run reads the repository and
 * answers with a plan, the person approves it, and only then does a build start from it.
 */
final class CodingPlanFirstTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string PLAN = "1. What changes: app/Foo.php gains a bar() method.\n2. Approach: reuse Baz.";

    public function testAPlanRunMayNotEditOrRunWritingCommands(): void
    {
        $plan = $this->permissions(planOnly: true);
        $build = $this->permissions(planOnly: false);

        $this->assertSame('deny', $plan['edit']);
        $this->assertArrayNotHasKey('git grep *', $plan['bash']);
        $this->assertSame('allow', $plan['bash']['git log*']);
        $this->assertArrayNotHasKey('php *', $plan['bash']);
        $this->assertArrayNotHasKey('npm *', $plan['bash']);
        $this->assertArrayNotHasKey('git *', $plan['bash'], 'git commit and push are not reading.');
        $this->assertSame('allow', $build['edit']);
        $this->assertSame('allow', $build['bash']['php *']);
    }

    public function testAPlanRunCannotWriteThroughTheShellOrAReadingCommandsOptions(): void
    {
        $bash = $this->permissions(planOnly: true)['bash'];
        $rules = array_keys($bash);
        $lastAllow = max(array_keys(array_filter(array_values($bash), fn (string $rule): bool => $rule === 'allow')));

        foreach (['*>*', '*|*', '*;*', '*&*', '*`*', '*$(*', 'find *-exec*', 'find *-delete*', 'git *--ou*'] as $pattern) {
            $this->assertSame('deny', $bash[$pattern] ?? null, $pattern . ' is refused.');
            $this->assertGreaterThan($lastAllow, array_search($pattern, $rules, true), $pattern . ' comes after every allow: the last match wins.');
        }
    }

    public function testAFinishedPlanRunIsPostedAndKeptAndWaitsForApproval(): void
    {
        Notification::fake();
        [$run, $channel] = $this->planRun();

        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();

        $task = $run->task->refresh();
        $this->assertSame(TaskStatusEnum::WAITING->value, $task->status);
        $this->assertSame(self::PLAN, $task->result['worker_summary'] ?? null);
        $this->assertSame('planned', $task->result['outcome'] ?? null);
        $this->assertSame(PlanStatusEnum::AWAITING_APPROVAL->value, $task->plan->refresh()->status);
        $this->assertNotSame([], $this->saidIn($channel, 'app/Foo.php gains a bar() method'));
        $this->assertNotSame([], $this->saidIn($channel, 'Plan ready for your review'));
    }

    public function testAPlanRunThatWroteNothingFails(): void
    {
        Notification::fake();
        [$run] = $this->planRun();

        new FinalizeHarnessSessionAction($run, $this->finished('   '))->execute();

        $this->assertSame(TaskStatusEnum::BLOCKED->value, $run->task->refresh()->status);
    }

    public function testABuildIsRefusedUntilAPersonApprovesThePlan(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();

        try {
            ApprovedCodingPlan::forJob($run->agent, $run->task_id);
            $this->fail('An unapproved plan must not be built.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has not been approved', $e->getMessage());
        }

        new ApprovePlanAction($run->plan->refresh(), static::$cachedUser, approved: true, reviewOutcome: 'go')->execute();
        $approved = ApprovedCodingPlan::forJob($run->agent, $run->task_id);

        $brief = $approved->brief('Add bar() to Foo.');
        $this->assertStringStartsWith('Add bar() to Foo.', $brief);
        $this->assertStringContainsString('This plan was approved by', $brief);
        $this->assertStringContainsString(self::PLAN, $brief);

        $build = $this->makeTask($this->makePlan([], $run->agent), TaskStatusEnum::IN_PROGRESS);
        $this->assertSame($build, $approved->build(fn (): Task => $build));

        $planning = $run->task->refresh();
        $this->assertSame(TaskStatusEnum::DONE->value, $planning->status);
        $this->assertSame($build->getId(), $planning->result['built_as_job'] ?? null);
        $this->assertSame(PlanStatusEnum::DONE->value, $planning->plan->refresh()->status);

        $this->expectException(ValidationException::class);
        ApprovedCodingPlan::forJob($run->agent, $run->task_id);
    }

    public function testAPlanIsBuiltOnceEvenWhenTwoCallsHoldItApproved(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();
        new ApprovePlanAction($run->plan->refresh(), static::$cachedUser, approved: true, reviewOutcome: 'go')->execute();
        $first = ApprovedCodingPlan::forJob($run->agent, $run->task_id);
        $second = ApprovedCodingPlan::forJob($run->agent, $run->task_id);
        $build = $this->makeTask($this->makePlan([], $run->agent), TaskStatusEnum::IN_PROGRESS);

        $first->build(fn (): Task => $build);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already been built');
        $second->build(fn (): Task => $this->fail('A second build must not start.'));
    }

    public function testAnApprovedPlanIsBuiltOnlyInItsOwnRepository(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        $run->plan->input = [...(array) $run->plan->input, 'repo_slug' => 'acme/shop'];
        $run->plan->saveOrFail();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();
        new ApprovePlanAction($run->plan->refresh(), static::$cachedUser, approved: true, reviewOutcome: 'go')->execute();
        $approved = ApprovedCodingPlan::forJob($run->agent, $run->task_id);

        $this->assertSame('acme/shop', $approved->repository(null));
        $this->assertSame('acme/shop', $approved->repository('shop'));
        $this->assertSame('acme/shop', $approved->repository('https://github.com/acme/shop'));

        $this->expectException(ValidationException::class);
        $approved->repository('acme/other');
    }

    public function testAPlanRunCannotBeContinuedIntoABuild(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        $run->branch = 'agent/plan-' . $run->task_id;
        $run->saveOrFail();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();

        $result = new ContinueHarnessCodingJobTool($run->agent, requestedBy: static::$cachedUser)
            ->__invoke($run->task_id, 'Now build it.');

        $this->assertFalse($result['success'] ?? true);
        $this->assertStringContainsString('plan run', (string) ($result['error'] ?? ''));
    }

    public function testAPullRequestIsTitledByTheRunNotByTheBriefCutMidWord(): void
    {
        [$run] = $this->codingJobInAConversation(HarnessStatusEnum::COMPLETED);
        $run->task->title = 'In the root of this repository, open the file hello_world.txt and add a greeting line';
        $run->task->saveOrFail();
        $run->refresh();
        $title = fn (): string => new ReflectionMethod(PushSessionAction::class, 'title')
            ->invoke(new PushSessionAction($run));

        $run->handoff = (string) json_encode(['title' => 'Add a greeting to hello_world.txt', 'done' => ['Added it']]);
        $this->assertSame('Add a greeting to hello_world.txt', $title());

        $run->handoff = (string) json_encode(['done' => ['Added a greeting line to hello_world.txt']]);
        $this->assertSame('Added a greeting line to hello_world.txt', $title());

        $run->handoff = null;
        $this->assertSame('In the root of this repository, open the file hello_world.txt and add...', $title());
    }

    public function testAJobsWorkCanBeRunWithoutChangingIt(): void
    {
        Queue::fake();
        Notification::fake();
        [$build] = $this->codingJobInAConversation(HarnessStatusEnum::COMPLETED, agent: $this->engineer());
        $build->branch = 'agent/build-' . $build->task_id;
        $build->saveOrFail();

        $result = new ContinueHarnessCodingJobTool($build->agent, requestedBy: static::$cachedUser)
            ->__invoke($build->task_id, 'Run the app and take a screenshot of the home page.', expects_changes: false);

        $this->assertTrue($result['success'] ?? false, (string) json_encode($result));
        $this->assertFalse((bool) AgentTaskSession::query()->forTask((int) $result['job_id'])->latest('id')->first()?->expects_changes);
    }

    /** A rejection stamps the same reviewer fields as an approval. */
    public function testARejectedPlanIsNeverBuilt(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();
        new ApprovePlanAction($run->plan->refresh(), static::$cachedUser, approved: false, reviewOutcome: 'no')->execute();

        $this->expectException(ValidationException::class);
        ApprovedCodingPlan::forJob($run->agent, $run->task_id);
    }

    public function testAJobThatIsNotAPlanRunHasNoPlanToBuildFrom(): void
    {
        [$run] = $this->codingJobInAConversation();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is not a plan run');

        ApprovedCodingPlan::forJob($run->agent, $run->task_id);
    }

    public function testApprovingACodingPlanWakesTheEngineerToBuildFromIt(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();
        $plan = new ApprovePlanAction($run->plan->refresh(), static::$cachedUser, approved: true)->execute();

        $job = new WakeAgentForPlanJob($plan, WakeAgentForPlanJob::REASON_APPROVED);
        $prompt = new ReflectionMethod($job, 'buildMessage')->invoke($job);

        $this->assertStringContainsString('[NS:coding_plan_approved]', $prompt);
        $this->assertStringContainsString('approved_plan_of=' . $run->task_id, $prompt);
    }

    /**
     * The generic approve tool takes the plan record's id, which the Engineer never sees; the coding tool takes
     * the job id it already holds.
     */
    public function testTheEngineerRecordsThePersonsApprovalByTheJobId(): void
    {
        Notification::fake();
        [$run] = $this->planRun();
        new FinalizeHarnessSessionAction($run, $this->finished(self::PLAN))->execute();
        $tool = new ApproveHarnessCodingPlanTool($run->agent, static::$cachedUser);

        $result = $tool($run->task_id, true, 'I agree, also add a footer');

        $this->assertTrue($result['success']);
        $plan = $run->plan->refresh();
        $this->assertSame(PlanStatusEnum::ACTIVE->value, $plan->status);
        $this->assertSame(static::$cachedUser->getId(), $plan->approved_by_user_id);
        $this->assertSame('I agree, also add a footer', $plan->review_outcome);
        $this->assertSame('noop', $tool($run->task_id, true)['outcome'], 'A second approval records nothing.');

        [$build] = $this->codingJobInAConversation();
        $this->assertSame('invalid_args', $tool($build->task_id, true)['outcome'], 'A normal job has no plan to approve.');

        // Only the asker or the plan's owner is recorded as the approver.
        [$another] = $this->planRun();
        new FinalizeHarnessSessionAction($another, $this->finished(self::PLAN))->execute();
        $bystander = new ApproveHarnessCodingPlanTool($another->agent, $this->makeAgentUser(app(Apps::class)));
        $this->assertSame('denied', $bystander($another->task_id, true)['outcome']);
        $this->assertSame(PlanStatusEnum::AWAITING_APPROVAL->value, $another->plan->refresh()->status);
    }

    public function testTheEngineerMayRecordAnApprovalOnlyWithAPersonAtTheKeyboard(): void
    {
        $agent = $this->engineer();

        $this->assertContains('approve_coding_plan', $this->toolNames($agent, unattended: false));
        $this->assertNotContains('approve_coding_plan', $this->toolNames($agent, unattended: true));
    }

    /**
     * @return array{0: AgentTaskSession, 1: mixed}
     */
    private function planRun(): array
    {
        return $this->codingJobInAConversation(
            HarnessStatusEnum::RUNNING,
            planInput: [AgentTaskSession::PLAN_ONLY => true],
            agent: $this->engineer(),
        );
    }

    private function finished(string $reply): HarnessTick
    {
        return new HarnessTick(
            status: HarnessStatusEnum::IDLE,
            usage: new HarnessUsage(),
            turnReply: $reply,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function permissions(bool $planOnly): array
    {
        $builder = new SessionConfigBuilder(app(Apps::class), planOnly: $planOnly);

        return new ReflectionMethod($builder, 'permissions')->invoke($builder);
    }

    /**
     * With a login of its own: an agent on the person's login cannot tell that person is there.
     */
    private function engineer(): Agent
    {
        $type = AgentType::factory()->withAppId(app(Apps::class)->getId())->create([
            'provider' => 'neuron',
            'handler' => SelfHostedProgrammingAgent::class,
        ]);
        $agent = $this->makeAgent();
        $agent->agent_type_id = $type->getId();
        $agent->saveOrFail();

        return $agent->refresh();
    }

    /**
     * @return list<string>
     */
    private function toolNames(Agent $agent, bool $unattended): array
    {
        // A person of its own: CI's test user is the company's AI user, which never counts as a person present.
        $handler = new SelfHostedProgrammingAgent();
        $handler->setConfiguration($agent, user: $this->makeAgentUser(app(Apps::class)));
        $handler->setUnattendedTurn($unattended);

        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);

        return array_values(array_map(fn (object $tool): string => $tool->getName(), $tools));
    }
}
