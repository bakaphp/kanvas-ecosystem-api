<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\Intelligence\Agents\Enums\ConversationMessageKindEnum;
use Kanvas\Intelligence\Agents\Jobs\RespondToMentionJob;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Capability\Enums\McpAsyncJobStatusEnum;
use Kanvas\NervousSystem\Capability\Models\McpAsyncJob;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportStuckPlanJob;
use Kanvas\NervousSystem\Plan\Jobs\RunTaskWorkerJob;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForTaskJob;
use Kanvas\NervousSystem\Project\Jobs\WakeWorkerForPlanJob;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\DelegatesWork;

/** An agent that ends its turn with a question in a note, and its task still pending, is heard by whoever asked. */
final class AgentStoppedWithOpenWorkTest extends TestCase
{
    use DatabaseTransactions;
    use DelegatesWork;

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

    /** "The video has started" is not the finished video: the task waits for it, and nobody is told it stopped. */
    #[DataProvider('taskTurns')]
    public function testATurnThatStartedABackgroundJobParksItsTask(string $jobClass): void
    {
        [$plan, $task] = $this->delegatedWork();
        $session = Session::firstOrCreateForEntity($task, create: ['agents_id' => $task->agent_id]);
        $running = new McpAsyncJob();
        $running->forceFill([
            'apps_id' => $plan->apps_id,
            'companies_id' => $plan->companies_id,
            'agents_id' => $task->agent_id,
            'integrations_id' => 1,
            'users_id' => $plan->users_id,
            'session_uuid' => $session->uuid,
            'start_tool' => 'generate_video',
            'external_id' => 'v-1',
            'status' => McpAsyncJobStatusEnum::RUNNING->value,
            'expires_at' => now()->addHour(),
        ])->saveOrFail();
        $this->fakeJobs();

        new $jobClass($task)->handle();

        $this->assertSame(TaskStatusEnum::WAITING->value, $task->refresh()->status);
        Bus::assertNotDispatched(ReportStuckPlanJob::class);
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function taskTurns(): array
    {
        return [
            'board turn' => [WakeAgentForTaskJob::class],
            'worker' => [RunTaskWorkerJob::class],
        ];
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

    public function testAFinishedStepStartsTheCountAgain(): void
    {
        [$plan, $task] = $this->delegatedWork();
        $this->stopUntilTheLimit($plan);

        $finished = $task->replicate(['uuid']);
        $finished->status = TaskStatusEnum::DONE->value;
        $finished->completed_at = now();
        $finished->save();
        $this->travel(1)->minutes();
        $this->report($plan);

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 4);
        $this->assertStringNotContainsString(
            'do not send it back again',
            (string) Bus::dispatched(WakeAgentForProjectJob::class)->last()->triggerMessage,
        );
    }

    /** Only a person's own words count: the prompt of a wake is a user row too. */
    #[DataProvider('chatRows')]
    public function testOnlyThePersonsMessageStartsTheCountAgain(array $row, int $reports): void
    {
        [$plan] = $this->delegatedWork();
        $session = $this->askedInAChat($plan);
        $this->stopUntilTheLimit($plan);

        $this->chatRow($session, $row);
        $this->travel(1)->minutes();
        $this->report($plan->refresh());

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, $reports);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function chatRows(): array
    {
        return [
            'the person' => [['role' => 'user'], 4],
            'an agent reply' => [['role' => 'assistant'], 3],
            'the prompt of a wake' => [['role' => 'user', 'is_public' => 0], 3],
            'a compaction summary' => [['role' => 'user', 'kind' => ConversationMessageKindEnum::SUMMARY->value], 3],
        ];
    }

    private function stopUntilTheLimit(Plan $plan): void
    {
        $this->fakeJobs();

        foreach (range(1, 4) as $stop) {
            $this->report($plan);
        }

        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 3);
        $this->travel(1)->minutes();
    }

    private function askedInAChat(Plan $plan): Session
    {
        $session = Session::create([
            'uuid' => 'ai-assist-' . fake()->unique()->lexify('??????????'),
            'apps_id' => $plan->apps_id,
            'companies_id' => $plan->companies_id,
            'entity_namespace' => Users::class,
            'entity_id' => $this->user()->getId(),
            'agents_id' => $plan->created_by_agent_id,
            'channel_id' => 0,
            'content' => '',
            'user' => ['id' => $this->user()->getId()],
        ]);
        $plan->rememberOrigin($session);

        return $session;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function chatRow(Session $session, array $row): void
    {
        $conversation = AgentConversation::create([
            'id' => (string) Str::uuid7(),
            'user_id' => $this->user()->getId(),
            'agent_id' => $session->agents_id,
            'apps_id' => $session->apps_id,
            'companies_id' => $session->companies_id,
            'title' => $session->uuid,
        ]);

        AgentConversationMessage::create([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $conversation->id,
            'user_id' => $this->user()->getId(),
            'agent' => 'test',
            'content' => 'Go ahead.',
            'attachments' => [],
            'steps' => [],
            'usage' => [],
            'meta' => [],
            'is_public' => 1,
            ...$row,
        ]);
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
}
