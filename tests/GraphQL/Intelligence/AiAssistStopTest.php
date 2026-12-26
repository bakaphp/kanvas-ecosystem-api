<?php

declare(strict_types=1);

namespace Tests\GraphQL\Intelligence;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Events\AgentChatCancelledEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatFailedEvent;
use Kanvas\Intelligence\Agents\Jobs\ProcessAgentChatTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AgentTurnCancellationService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\GraphQL\Intelligence\Concerns\AsksAiAssist;
use Tests\Stubs\Intelligence\FakeAgentHandler;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\Stubs\Intelligence\LeadSummaryInternalAgentStub;
use Tests\Stubs\Intelligence\LeadSummaryStubProviders;
use Tests\TestCase;
use Tests\Traits\MakesLeadConversations;
use Tests\Workflow\Support\WatchesWorkflowEvents;

/**
 * Stop names the question it is for: the whole team asks on one customer's thread.
 *
 * Serial: it turns AI Assist on for the company, a setting every paratest process shares.
 */
#[Group('serial')]
final class AiAssistStopTest extends TestCase
{
    use AsksAiAssist;
    use DatabaseTransactions;
    use MakesLeadConversations;
    use WatchesWorkflowEvents;

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.driver' => 'null']);
        Queue::fake();
        FakeNeuronProvider::$lastMessages = [];
        LeadSummaryStubProviders::reset();
        LeadSummaryStubProviders::$window = 50_000;
        auth()->user()->getCurrentCompany()->set(ConfigurationEnum::AI_ASSIST_ENABLED->value, true);
    }

    protected function tearDown(): void
    {
        // Settings are written to Redis first, which no transaction rolls back.
        Companies::getById((int) self::$cachedUser->currentCompanyId())->del(ConfigurationEnum::AI_ASSIST_ENABLED->value);

        parent::tearDown();
    }

    /** Both wait in line when the stop lands, so it has to hold until its own turn starts. */
    public function testStopEndsOnlyThatQuestion(): void
    {
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $stopped = $this->askQueued($lead, $agent, 'Draft a long proposal');
        $kept = $this->askQueued($lead, $agent, 'Is she coming on Friday?');

        $this->assertTrue($this->stop($lead, $agent, $stopped)->json('data.aiAgentCancelChat'));
        $this->runTurnOf($stopped);
        $this->assertSame([], FakeNeuronProvider::$lastMessages, 'The model was never asked');
        $this->runTurnOf($kept);

        $this->assertNull($this->replyTo($stopped));
        $this->assertSame('stopped', $this->statusOf($stopped));
        $this->assertNotNull($this->replyTo($kept));
        $this->assertNull($this->statusOf($kept));
    }

    public function testOnlyWhoAskedCanStopIt(): void
    {
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $question = $this->askQueued($lead, $agent, 'Is she coming on Friday?');
        $companyId = (int) auth()->user()->getCurrentCompany()->getId();

        $teammate = $this->createUser();
        $teammate->default_company = $companyId;
        $teammate->saveQuietly();
        $teammate->set(Companies::cacheKey(), $companyId);
        $this->actingAs($teammate, 'api');

        $response = $this->stop($lead, $agent, $question);

        $this->assertSame('Only the person who asked can stop this question.', $response->json('errors.0.message'));
        $this->assertFalse(AgentTurnCancellationService::isRequestedForQuestion($question));
    }

    public function testALateStopLeavesTheNextQuestionAlone(): void
    {
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $session = $this->personSession($lead->people);
        $answered = $this->askQueued($lead, $agent, 'Is she coming on Friday?');
        $this->runTurnOf($answered);
        $this->assertNotNull($this->replyTo($answered));

        $this->assertFalse($this->stop($lead, $agent, $answered)->json('data.aiAgentCancelChat'));
        $this->assertFalse(AgentTurnCancellationService::isRequested($session->uuid), 'Never a stop for the whole thread');

        // The race the answer above cannot close: the stop was taken as the turn was already ending.
        AgentTurnCancellationService::requestForQuestion($answered);
        $next = $this->askQueued($lead, $agent, 'And on Saturday?');
        $this->runTurnOf($next);

        $this->assertNotNull($this->replyTo($next));
        $this->assertNull($this->statusOf($next));
    }

    public function testAnAssistStopNamesItsQuestion(): void
    {
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $question = $this->askQueued($lead, $agent, 'Is she coming on Friday?');
        $this->runTurnOf($question);
        $feed = new PeopleAiAssistChannelService()->findForPeople($lead->people);
        $fromAnOlderApp = $this->leadMessage(
            $lead,
            'Asked with createMessage',
            payload: ['from_human' => true, 'from_me' => true],
        );
        $feed->addMessage($fromAnOlderApp);

        $this->assertSame('Name the question to stop.', $this->stop($lead, $agent, null)->json('errors.0.message'));

        foreach ([999999999, (int) $this->replyTo($question)->getId(), (int) $fromAnOlderApp->getId()] as $notAQuestion) {
            $this->assertSame(
                'Question not found.',
                $this->stop($lead, $agent, $notAQuestion)->json('errors.0.message'),
            );
        }

        $this->assertFalse(AgentTurnCancellationService::isRequested($this->personSession($lead->people)->uuid));
    }

    public function testTheQuestionRemembersHowItEnded(): void
    {
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $stopped = $this->askQueued($lead, $agent, 'Draft a long proposal');
        $failed = $this->askQueued($lead, $agent, 'Is she coming on Friday?');
        $updated = $this->watchWorkflowEvent(WorkflowEnum::UPDATED->value, Message::class);
        $announced = [];
        foreach ([AgentChatCancelledEvent::class, AgentChatFailedEvent::class] as $ended) {
            Event::listen($ended, function (AgentChatCancelledEvent|AgentChatFailedEvent $event) use (&$announced): void {
                $question = (int) $event->broadcastWith()['question_id'];
                $announced[$question] = [$event->broadcastAs(), $this->statusOf($question)];
            });
        }

        $this->assertTrue($this->stop($lead, $agent, $stopped)->json('data.aiAgentCancelChat'));
        $this->runTurnOf($stopped);
        $lead->softDelete();
        $this->runTurnOf($failed);

        $this->assertSame(
            [
                $stopped => ['agent.chat.cancelled', 'stopped'],
                $failed => ['agent.chat.failed', 'failed'],
            ],
            $announced,
            'Saved before it is announced',
        );
        $this->assertSame('Draft a long proposal', Message::getById($stopped)->contentText());
        $this->assertCount(0, $this->firedWith($updated));
        $this->assertFalse($this->stop($lead, $agent, $failed)->json('data.aiAgentCancelChat'), 'It is over');
    }

    public function testAStoppedQuestionIsNotReadAgain(): void
    {
        [$lead, $agent] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $answered = $this->askQueued($lead, $agent, 'Is she coming on Friday?');
        $this->runTurnOf($answered);
        $stopped = $this->askQueued($lead, $agent, 'Draft a long proposal');
        $this->stop($lead, $agent, $stopped);
        $this->runTurnOf($stopped);

        $this->runTurnOf($this->askQueued($lead, $agent, 'And on Saturday?'));

        $this->assertStringContainsString('Is she coming on Friday?', $this->sentToTheModel());
        $this->assertStringContainsString('And on Saturday?', $this->sentToTheModel());
        $this->assertStringNotContainsString('Draft a long proposal', $this->sentToTheModel());
    }

    public function testOnlyAgentsThatCheckCanBeStopped(): void
    {
        [$lead] = $this->openAssist(LeadSummaryInternalAgentStub::class);
        $this->assertTrue($this->canStop($lead));

        [$answersWhole, $agent] = $this->openAssist(FakeAgentHandler::class);
        $this->assertFalse($this->canStop($answersWhole));

        $question = $this->askQueued($answersWhole, $agent, 'Is she coming on Friday?');
        $this->assertSame(
            'This agent cannot be stopped.',
            $this->stop($answersWhole, $agent, $question)->json('errors.0.message'),
        );
    }

    private function askQueued(Lead $lead, Agent $agent, string $question): int
    {
        $response = $this->ask($lead, $agent, ['async' => true, 'message' => $question]);
        $this->assertAsked($response);

        return (int) $response->json('data.aiAgentUserChat.question_id');
    }

    private function runTurnOf(int $question): void
    {
        $this->runTurn(Queue::pushed(
            ProcessAgentChatTurnJob::class,
            fn (ProcessAgentChatTurnJob $job): bool => $job->questionId === $question,
        )->sole());
    }

    private function stop(Lead $lead, Agent $agent, ?int $question): TestResponse
    {
        return $this->graphQL('
            mutation($input: CancelAgentChatInput!) {
                aiAgentCancelChat(input: $input)
            }
        ', [
            'input' => [
                'agent_id' => (string) $agent->getId(),
                'session_id' => $this->personSession($lead->people)->uuid,
                'question_id' => $question,
            ],
        ]);
    }

    private function replyTo(int $question): ?Message
    {
        return Message::query()->where('parent_id', $question)->where('response_message_id', $question)->first();
    }

    private function statusOf(int $question): ?string
    {
        return Message::getById($question)->getMessage()['turn_status'] ?? null;
    }

    private function canStop(Lead $lead): bool
    {
        return $this->graphQL('
            query($id: Mixed!) {
                peoples(where: { column: ID, operator: EQ, value: $id }) {
                    data { aiAssist { can_stop } }
                }
            }
        ', ['id' => $lead->people->getId()])->json('data.peoples.data.0.aiAssist.can_stop');
    }
}
