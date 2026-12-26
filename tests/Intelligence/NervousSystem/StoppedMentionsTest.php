<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\ClaudeAgent\AgentTypes\ClaudeAgent;
use Kanvas\Intelligence\Agents\Jobs\RespondToMentionJob;
use Kanvas\Intelligence\Agents\Listeners\RespondToAgentMentionListener;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\CommentOnNervousSystemPlanTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem\ResumeAgentMentionsTool;
use Kanvas\Intelligence\Agents\Services\AgentConversationBudget;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Plan\Support\MentionHandle;
use Kanvas\NervousSystem\Project\Actions\ReportStoppedMentionsAction;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Services\ProjectMentionTriggerService;
use Kanvas\NervousSystem\Project\Support\ChannelBoard;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\PostChannelMessageAction;
use Kanvas\Social\Messages\Events\MessageMentionsStoredEvent;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\DelegatesWork;

/** Two agents cannot mention each other forever, and work that stops because of it is never silent. */
final class StoppedMentionsTest extends TestCase
{
    use DatabaseTransactions;
    use DelegatesWork;

    protected $connectionsToTransact = ['mysql', 'intelligence', 'social'];

    public function testAFinishedStepGivesTheMentionsBackOnThePlanAndItsProject(): void
    {
        [$plan, $task] = $this->teamPlan();
        $boards = [$this->board($plan), $plan->project->defaultChannel];

        foreach ($boards as $board) {
            $this->assertNotNull($board);
            $this->exhaust($board);
        }

        $this->finish($task);

        foreach ($boards as $board) {
            $this->assertTrue(AgentConversationBudget::spend($board));
            $this->assertSame(1, AgentConversationBudget::used($board));
        }
    }

    public function testAStepFinishedBeforeTheMentionsDoesNotRefillThem(): void
    {
        [$plan, $task] = $this->teamPlan();
        $this->finish($task);
        $this->travel(1)->minutes();

        $this->exhaust($this->board($plan));

        $this->assertFalse(AgentConversationBudget::spend($this->board($plan)));
    }

    public function testARefusedMentionTellsTheProjectManagerOnce(): void
    {
        [$plan] = $this->teamPlan();
        $this->exhaust($this->board($plan));

        $this->mentionWorker($plan, 'you have the go-ahead for B and C');
        $this->mentionWorker($plan, 'please do not wait for another');

        Bus::assertNotDispatched(RespondToMentionJob::class);
        Bus::assertDispatchedTimes(WakeAgentForProjectJob::class, 1);
        Bus::assertDispatched(
            WakeAgentForProjectJob::class,
            fn (WakeAgentForProjectJob $job): bool => $job->reason === WakeAgentForProjectJob::REASON_MENTIONS_STOPPED
                && str_contains((string) $job->triggerMessage, 'the go-ahead for B and C')
                && str_contains((string) $job->triggerMessage, (string) $plan->agent->name)
        );
    }

    public function testWithNoManagerThePersonWhoAskedIsCalledOnTheBoard(): void
    {
        [$plan] = $this->teamPlan();
        $asker = $this->someoneElse();
        $plan->origin_users_id = $asker->getId();
        $plan->saveQuietly();
        $plan->project->pmAgent->update(['is_active' => false]);
        $this->exhaust($this->board($plan));

        $this->mentionWorker($plan, 'you have the go-ahead');
        $this->mentionWorker($plan, 'please go on');

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
        $notices = $this->board($plan)->messages()->get()
            ->map(fn (Message $message): string => $message->contentText())
            ->filter(fn (string $text): bool => str_contains($text, 'back and forth'));
        $this->assertCount(1, $notices);
        $this->assertStringStartsWith('@' . MentionHandle::forUser($asker, $plan->app) . ' ', $notices->first());
    }

    /** The plan listener wakes it and charges the hop, so the mention path must not charge or report it too. */
    public function testAHostedAgentsLastMentionIsNotReportedAsMissed(): void
    {
        [$plan] = $this->teamPlan();
        $plan->agent->type->update(['handler' => ClaudeAgent::class]);
        $this->exhaust($this->board($plan));

        $this->mentionWorker($plan->fresh(), 'you have the go-ahead');

        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }

    /** It is sent once, often while the manager's own turn holds the lock. */
    public function testThatReportWaitsForTheManagersCurrentTurn(): void
    {
        [$plan] = $this->teamPlan();

        [$lock] = new WakeAgentForProjectJob(
            $plan->project,
            WakeAgentForProjectJob::REASON_MENTIONS_STOPPED,
        )->middleware();

        $this->assertInstanceOf(WithoutOverlapping::class, $lock);
        $this->assertNotNull($lock->releaseAfter);
    }

    public function testAJobsOutcomeIsDeliveredAndCostsNothing(): void
    {
        [$plan] = $this->teamPlan();
        $board = $this->board($plan);
        $this->exhaust($board);

        $this->mentionWorker($plan, 'Coding job finished', ['alert' => 'coding-job-alert']);
        Bus::assertDispatchedTimes(RespondToMentionJob::class, 1);

        AgentConversationBudget::reset($board);
        $this->mentionWorker($plan, 'Coding job finished again', ['alert' => 'coding-job-alert']);
        $this->assertSame(0, AgentConversationBudget::used($board));
    }

    public function testTheManagerCanResumeThemAndNotForeverWithoutProgress(): void
    {
        [$plan, $task] = $this->teamPlan();
        $resume = $this->resumeToolOf($plan->createdByAgent);

        foreach (range(1, 3) as $time) {
            $this->exhaust($this->board($plan));
            $this->assertTrue($resume($plan->getId(), 'They were close.')['success'], "Resume {$time}");
            $this->assertFalse(AgentConversationBudget::isSpent($this->board($plan)));
        }

        $this->exhaust($this->board($plan));
        $this->assertSame('denied', $resume($plan->getId(), 'Once more.')['outcome']);
        $this->assertTrue(AgentConversationBudget::isSpent($this->board($plan)));

        $this->finish($task);
        $this->assertTrue($resume($plan->getId(), 'A step finished.')['success']);
    }

    public function testOnlyTheProjectsManagerMayResumeThem(): void
    {
        [$plan] = $this->teamPlan();
        $this->exhaust($this->board($plan));

        $this->assertSame('denied', $this->resumeToolOf($plan->agent)($plan->getId(), 'I need it.')['outcome']);
        $this->assertSame('invalid_args', $this->resumeToolOf($plan->createdByAgent)($plan->getId(), ' ')['outcome']);
        $this->assertTrue(AgentConversationBudget::isSpent($this->board($plan)));
    }

    public function testTheCommentToolSaysNobodyWasWoken(): void
    {
        [$plan] = $this->teamPlan();
        $manager = $plan->createdByAgent;
        $tool = new CommentOnNervousSystemPlanTool()->withContext($plan->app, $plan->company, $manager->user);
        $mention = '@' . $this->handleOf($plan->agent);

        $this->assertArrayNotHasKey('note', $tool($plan->getId(), $mention . ' go ahead.'));

        $this->exhaust($this->board($plan));

        $this->assertStringContainsString('NO agent was woken', $tool($plan->getId(), $mention . ' again.')['note']);
        $this->assertStringNotContainsString(
            'NO agent was woken',
            $tool($plan->getId(), 'Only a note.')['note'] ?? '',
        );
    }

    /** An agent sharing the owner's login took the owner's mentions and answered in their name. */
    public function testAMentionOfTheCompanyOwnerNeverReachesAnAgent(): void
    {
        $owner = $this->someoneElse();
        $agent = $this->agentNamed('Shared ', $owner);
        $company = $agent->company;

        $this->assertTrue($agent->is(Agent::reachedByMention($owner->getId(), $agent->app, $company)));

        $company->users_id = $owner->getId();
        $this->assertNull(Agent::reachedByMention($owner->getId(), $agent->app, $company));
    }

    public function testAnAgentThatIsTurnedOffIsNotReachedByMention(): void
    {
        $agent = $this->agentNamed('Off ', $this->someoneElse());
        $agent->is_active = false;
        $agent->saveQuietly();

        $this->assertNull(Agent::reachedByMention((int) $agent->user_id, $agent->app, $agent->company));
    }

    /** The owner's login hides an agent from mentions, not from having written its own message. */
    #[DataProvider('repliesToTheOwnersAgent')]
    public function testAnAgentOnTheOwnersLoginIsStillTheAuthorOfWhatItWrote(bool $named): void
    {
        [$plan] = $this->teamPlan();
        $owner = $this->someoneElse();
        $asker = $this->agentNamed('Shared ', $owner);
        $message = new PostPlanActivityMessageAction($plan, 'Any news?', author: $owner)->execute();
        $this->assertNotNull($message);
        $worker = $plan->agent;
        $worker->company->users_id = $owner->getId();
        $reply = new PostPlanActivityMessageAction(
            $plan,
            ($named ? '@' . $this->handleOf($asker) . ' ' : '') . 'Done.',
            author: $worker->user,
        )->execute();

        $this->assertStringContainsString(
            'agent_id=' . $asker->getId(),
            new ProjectMentionTriggerService()->buildTrigger($message),
        );

        new ReflectionMethod(RespondToMentionJob::class, 'notifyMentioner')
            ->invoke(new RespondToMentionJob($worker, $message), $reply, $asker);

        Bus::assertDispatched(
            RespondToMentionJob::class,
            fn (RespondToMentionJob $job): bool => $asker->is($job->agent)
        );
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function repliesToTheOwnersAgent(): array
    {
        return ['a plain reply' => [false], 'a reply that names it' => [true]];
    }

    public function testAReportThatCouldNotBeQueuedIsTriedAgain(): void
    {
        [$plan] = $this->teamPlan();
        $board = $this->board($plan);
        $message = new PostPlanActivityMessageAction($plan, 'Go ahead.', author: $plan->createdByAgent->user)
            ->execute();
        $report = new ReportStoppedMentionsAction($board, $message, [$plan->agent]);
        $queue = app(Dispatcher::class);

        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));

        try {
            $report->execute();
            $this->fail('A report that was not queued must not read as sent.');
        } catch (RuntimeException) {
        }

        $this->app->instance(Dispatcher::class, $queue);
        $this->assertTrue($report->execute());
        $this->assertFalse($report->execute());
    }

    public function testABoardIsOnlyFoundInItsChannelsCompany(): void
    {
        [$plan] = $this->teamPlan();
        $board = $this->board($plan);
        $this->assertTrue($plan->is(ChannelBoard::of($board)));

        $board->setRelation('company', Companies::factory()->create());

        $this->assertNull(ChannelBoard::of($board));
    }

    /** Whoever typed it gets the answer, not an agent that happens to share their login. */
    public function testAPersonSharingALoginWithAnAgentIsAnsweredAsAPerson(): void
    {
        [$plan] = $this->teamPlan();
        $person = $this->someoneElse();
        $this->agentNamed('Shared ', $person);
        $message = new PostChannelMessageAction(
            channel: $this->board($plan),
            author: $person,
            verb: 'agent_reply',
            content: 'Any news?',
        )->execute();

        $this->assertStringContainsString('HUMAN member', new ProjectMentionTriggerService()->buildTrigger($message));

        new RespondToMentionJob($plan->agent, $message)->handle();

        $reply = $this->board($plan)->messages()->orderByDesc('messages.id')->first();
        $this->assertSame((int) $plan->agent->user_id, (int) $reply?->users_id);
        Bus::assertNotDispatched(RespondToMentionJob::class);
        $this->assertSame(0, AgentConversationBudget::used($this->board($plan)));
    }

    /**
     * @return array{0: Plan, 1: Task}
     */
    private function teamPlan(): array
    {
        Notification::fake();
        [$plan, $task] = $this->delegatedWork();

        // Each with a user of its own: the shared test user is behind thousands of agents.
        foreach ([$plan->createdByAgent, $plan->agent] as $agent) {
            $agent->user_id = $this->someoneElse()->getId();
            $agent->saveQuietly();
        }

        Bus::fake([RespondToMentionJob::class, WakeAgentForProjectJob::class]);

        return [$plan->fresh(), $task];
    }

    private function board(Plan $plan): Channel
    {
        return $plan->socialChannels()->firstOrFail();
    }

    private function exhaust(Channel $board): void
    {
        foreach (range(1, AgentConversationBudget::MAX_HOPS) as $hop) {
            AgentConversationBudget::spend($board);
        }

        $this->assertTrue(AgentConversationBudget::isSpent($board));
    }

    private function finish(Task $task): void
    {
        $this->travel(1)->minutes();
        $task->status = TaskStatusEnum::DONE->value;
        $task->completed_at = now();
        $task->saveQuietly();
    }

    private function handleOf(Agent $agent): string
    {
        return (string) MentionHandle::forUser($agent->user, $agent->app);
    }

    private function resumeToolOf(Agent $agent): ResumeAgentMentionsTool
    {
        return new ResumeAgentMentionsTool($agent)->withContext($agent->app, $agent->company, $agent->user);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mentionWorker(Plan $plan, string $text, array $payload = []): Message
    {
        $message = new PostPlanActivityMessageAction(
            $plan,
            $text,
            author: $plan->createdByAgent->user,
            extraPayload: $payload,
        )->execute();
        $this->assertNotNull($message);

        new RespondToAgentMentionListener()->handle(
            new MessageMentionsStoredEvent($message, [(int) $plan->agent->user_id]),
        );

        return $message;
    }
}
