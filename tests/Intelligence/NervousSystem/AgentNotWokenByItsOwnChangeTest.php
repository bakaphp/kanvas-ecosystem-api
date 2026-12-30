<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Actions\UpdateTaskStatusAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\NotifyPlanOwnerOfBlockedPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\NotifyPlanOwnerOfCompletedPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Services\BlockOutcomeDeliveryService;
use Kanvas\NervousSystem\Plan\Support\AnsweringTurn;
use Kanvas\NervousSystem\Project\Actions\EnsureCompanyOperationsProjectAction;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Users\Models\Users;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use RuntimeException;
use Tests\Stubs\Intelligence\ScriptedCompanyBrainAgentStub;
use Tests\TestCase;
use Tests\Traits\MakesCompanyBrain;
use Tests\Traits\MakesEmployees;
use Tests\Traits\MakesPlans;

/** An agent that changes a plan and says so in the same turn is not woken to say it a second time. */
final class AgentNotWokenByItsOwnChangeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCompanyBrain;
    use MakesEmployees;
    use MakesPlans;

    private const string BRAIN_SAYS = 'There is no Troubleshooting section. Which one did you mean?';

    protected array $connectionsToTransact = ['mysql', 'intelligence', 'social', 'workflow'];

    private Users $jenn;
    private Project $operations;
    private Session $conversation;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->bootCompanyBrain(ScriptedCompanyBrainAgentStub::class);
        $this->jenn = $this->makeEmployee();
        $this->operations = new EnsureCompanyOperationsProjectAction($this->tenantApp, $this->company)->execute();
        $this->conversation = $this->sessionWithBrain($this->jenn);

        ScriptedCompanyBrainAgentStub::$reply = self::BRAIN_SAYS;
        Notification::fake();
        Bus::fake([
            WakeAgentForProjectJob::class,
            ReportStuckPlanJob::class,
            NotifyPlanOwnerOfBlockedPlanJob::class,
            NotifyPlanOwnerOfCompletedPlanJob::class,
        ]);
    }

    #[Override]
    protected function tearDown(): void
    {
        ScriptedCompanyBrainAgentStub::$duringTheTurn = null;

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: PlanStatusEnum}>
     */
    public static function outcomes(): array
    {
        return [
            'blocked' => [PlanStatusEnum::BLOCKED],
            'cancelled' => [PlanStatusEnum::CANCELLED],
            'done' => [PlanStatusEnum::DONE],
        ];
    }

    #[DataProvider('outcomes')]
    public function testAChangeMadeWhileTellingThePersonIsSaidOnce(PlanStatusEnum $status): void
    {
        $plan = $this->handedOffPlan();

        $this->stoppedReport($plan, fn () => $this->movePlanTo($plan->fresh(), $status))->handle();
        $this->runAlerts();

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
        $this->assertSame(1, $this->messagesIn($this->conversation));
        $this->assertSame(1, $this->messagesIn($this->conversation, 'Which one did you mean?'));
    }

    #[DataProvider('outcomes')]
    public function testAChangeThePersonAskedForInTheChatIsNotRepeated(PlanStatusEnum $status): void
    {
        $plan = $this->handedOffPlan();

        $this->chat($this->jenn, fn () => $this->movePlanTo($plan->fresh(), $status));
        $said = $this->messagesIn($this->conversation);
        $this->runAlerts();

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
        $this->assertSame($said, $this->messagesIn($this->conversation));
    }

    /** The person saw an error instead of the answer, so the alert is the only thing that says it. */
    #[TestWith([true], 'answered with the fallback copy')]
    #[TestWith([false], 'thrown to the caller')]
    public function testAChatThatFailedAfterBlockingLetsTheAlertSpeak(bool $fallback): void
    {
        $plan = $this->handedOffPlan();
        $blockThenFail = function () use ($plan): never {
            $this->movePlanTo($plan->fresh(), PlanStatusEnum::BLOCKED);

            throw new RuntimeException('provider down');
        };

        try {
            $this->chat($this->jenn, $blockThenFail, $fallback);
        } catch (RuntimeException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }

        $said = $this->messagesIn($this->conversation);
        $this->runAlerts();

        $this->assertSame(PlanStatusEnum::BLOCKED->value, $plan->refresh()->status);
        $this->assertSame($said + 1, $this->messagesIn($this->conversation));
    }

    /** Its own wake tells that one; this reply was written without knowing about it. */
    public function testABlockSomebodyElseMadeDuringTheTurnIsNotAnsweredByItsReply(): void
    {
        $plan = $this->handedOffPlan();
        $otherAgent = new AnsweringTurn($this->makeAgent());

        $this->stoppedReport(
            $plan,
            fn () => $otherAgent->run(fn () => $this->movePlanTo($plan->fresh(), PlanStatusEnum::BLOCKED)),
        )->handle();

        $wake = Bus::dispatched(WakeAgentForProjectJob::class)->sole();
        $delivery = new BlockOutcomeDeliveryService($plan);

        $this->assertNotNull($wake->blockOutcomeId);
        $this->assertTrue($delivery->isAwaitingAnAnswer($wake->blockOutcomeId));
    }

    public function testSomeoneElsesChatStillTellsThePersonWhoAsked(): void
    {
        $plan = $this->handedOffPlan();

        $this->chat($this->human, fn () => $this->movePlanTo($plan->fresh(), PlanStatusEnum::CANCELLED));

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
    }

    /** A check-in's reply goes to the board, where the person who asked is not. */
    public function testAChangeMadeDuringACheckInStillTellsThePerson(): void
    {
        $plan = $this->handedOffPlan();
        ScriptedCompanyBrainAgentStub::$duringTheTurn = fn () => $this->movePlanTo(
            $plan->fresh(),
            PlanStatusEnum::BLOCKED,
        );

        new WakeAgentForProjectJob(
            $this->operations,
            WakeAgentForProjectJob::REASON_HEARTBEAT,
            wakeAgent: $this->brain,
        )->handle();

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
    }

    public function testASilentTurnThatBlockedThePlanLetsTheAlertSpeak(): void
    {
        $plan = $this->handedOffPlan();
        ScriptedCompanyBrainAgentStub::$reply = 'NO_UPDATE';

        $this->stoppedReport($plan, fn () => $this->movePlanTo($plan->fresh(), PlanStatusEnum::BLOCKED))->handle();
        $this->assertSame(0, $this->messagesIn($this->conversation));
        $this->runAlerts();

        $this->assertSame(1, $this->messagesIn($this->conversation));
    }

    public function testBlockingTheLastTaskWhileTellingThePersonBooksNoReport(): void
    {
        $plan = $this->handedOffPlan();
        $task = $this->makeTask($plan);
        $block = fn () => new UpdateTaskStatusAction(
            task: $task->fresh(),
            newStatus: TaskStatusEnum::BLOCKED,
            blockedReason: 'No such section.',
        )->execute();

        $this->stoppedReport($plan, $block)->handle();

        Bus::assertNotDispatched(ReportStuckPlanJob::class);
        $this->assertTrue($plan->refresh()->isStuck());
    }

    public function testAnotherAgentsBlockAfterTheTurnStillWakes(): void
    {
        $plan = $this->handedOffPlan();
        $this->stoppedReport($plan, fn () => null)->handle();

        $this->movePlanTo($plan->fresh(), PlanStatusEnum::BLOCKED);

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
    }

    public function testTheAgentIsToldToSpeakToThePersonDirectly(): void
    {
        $build = new ReflectionMethod(WakeAgentForProjectJob::class, 'buildMessage');
        $report = $this->stoppedReport($this->handedOffPlan(), fn () => null);
        $checkIn = new WakeAgentForProjectJob($this->operations, WakeAgentForProjectJob::REASON_HEARTBEAT);

        $this->assertStringContainsString('directly as "you"', $build->invoke($report));
        $this->assertStringNotContainsString('directly as "you"', $build->invoke($checkIn));
    }

    private function stoppedReport(Plan $plan, Closure $duringTheTurn): WakeAgentForProjectJob
    {
        ScriptedCompanyBrainAgentStub::$duringTheTurn = $duringTheTurn;

        return new WakeAgentForProjectJob(
            $this->operations,
            WakeAgentForProjectJob::REASON_PLAN_OUTCOME,
            'The plan has stopped.',
            wakeAgent: $this->brain,
            aboutPlan: $plan,
            factSaysWhatToDo: true,
        );
    }

    private function chat(Users $person, Closure $duringTheTurn, bool $fallback = false): void
    {
        ScriptedCompanyBrainAgentStub::$duringTheTurn = $duringTheTurn;

        new AgentChatKernel(
            agent: $this->brain,
            session: $this->conversation,
            message: 'Drop it.',
            user: $person,
            fallbackOnFailure: $fallback,
        )->execute();
    }

    private function runAlerts(): void
    {
        foreach ([NotifyPlanOwnerOfBlockedPlanJob::class, NotifyPlanOwnerOfCompletedPlanJob::class] as $alert) {
            Bus::dispatched($alert)->each(fn (object $job) => $job->withFakeQueueInteractions()->handle());
        }
    }

    private function handedOffPlan(): Plan
    {
        return $this->makePlan([
            'project_id' => $this->operations->getId(),
            'title' => 'Fix the Troubleshooting section',
            'created_by_agent_id' => $this->brain->getId(),
            'origin_users_id' => $this->jenn->getId(),
            'origin_session_id' => $this->conversation->getId(),
            'origin_channel_id' => $this->conversation->channel_id,
        ])->refresh();
    }
}
