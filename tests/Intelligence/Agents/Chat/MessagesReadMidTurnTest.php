<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Events\AgentChatCancelledEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatResponseEvent;
use Kanvas\Intelligence\Agents\Jobs\ProcessAgentChatTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;
use Kanvas\Intelligence\Agents\Services\AgentTurnCancellationService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Chat\Messages\ToolResultMessage;
use Tests\Stubs\Intelligence\WorkingNeuronAgentStub;
use Tests\TestCase;
use Tests\Traits\MakesAgents;

final class MessagesReadMidTurnTest extends TestCase
{
    use DatabaseTransactions;
    use MakesAgents;

    protected $connectionsToTransact = [null, 'intelligence', 'social'];

    private Agent $agent;

    private Session $session;

    private AgentThreadInboxService $inbox;

    protected function setUp(): void
    {
        parent::setUp();

        $type = AgentType::factory()
            ->withAppId(app(Apps::class)->getId())
            ->create(['provider' => 'neuron', 'handler' => WorkingNeuronAgentStub::class]);
        $this->agent = $this->makeAgentFor(auth()->user(), $type);
        WorkingNeuronAgentStub::reset();

        $sessionId = $this->graphQL('
            mutation($input: UserChatInput!) {
                aiAgentUserChat(input: $input) { session_id }
            }
        ', ['input' => [
            'agent_id' => (string) $this->agent->getId(),
            'message' => 'Hello',
            'async' => false,
        ]])->json('data.aiAgentUserChat.session_id');
        $this->session = Session::where('uuid', $sessionId)->firstOrFail();
        $this->inbox = new AgentThreadInboxService($sessionId, $this->agent->getId());

        config(['queue.default' => 'redis']);
        Queue::fake();
        Event::fake([AgentChatResponseEvent::class, AgentChatCancelledEvent::class]);
    }

    protected function tearDown(): void
    {
        WorkingNeuronAgentStub::reset();

        parent::tearDown();
    }

    public function testAMessageSentWhileTheAgentWorksChangesTheSameTurn(): void
    {
        WorkingNeuronAgentStub::reset(function (): void {
            $this->say('Use the other logo', 'request-2');
            $this->say('and make it blue', 'request-3');
        });

        $this->say('Build the page', 'request-1');

        $read = WorkingNeuronAgentStub::$scripted->secondCallMessages;
        $this->assertStringContainsString("Use the other logo\n\nand make it blue", array_last($read)->getContent());
        $this->assertInstanceOf(ToolResultMessage::class, $read[count($read) - 2]);
        $this->assertSame(1, WorkingNeuronAgentStub::$toolRuns);
        $this->assertTrue($this->inbox->isEmpty());

        Event::assertDispatchedTimes(AgentChatResponseEvent::class, 1);
        Event::assertDispatched(
            AgentChatResponseEvent::class,
            fn (AgentChatResponseEvent $event): bool => $event->broadcastWith()['response'] === 'Review done'
                && $event->broadcastWith()['request_ids'] === ['request-1', 'request-2', 'request-3']
        );
        $this->assertContains(
            "Build the page\n\nUse the other logo\n\nand make it blue",
            $this->session->fresh()->channel->messages()->get()
                ->map(fn (Message $message): string => (string) ($message->getMessage()['content'] ?? ''))
                ->all()
        );
    }

    public function testAJoinedMessageIsKeptWithItsOwnFilesOnly(): void
    {
        WorkingNeuronAgentStub::reset(fn () => $this->say(
            'Use the other logo',
            'request-2',
            ['https://files.invalid/new-logo.png']
        ));

        $this->say('Build the page', 'request-1', ['https://files.invalid/old-logo.png']);

        $attachments = $this->rows()
            ->where('role', 'user')
            ->whereNull('kind')
            ->mapWithKeys(fn (AgentConversationMessage $row): array => [
                $row->content => array_column((array) $row->attachments, 'url'),
            ]);
        $this->assertSame(
            ['https://files.invalid/old-logo.png'],
            $this->attachmentsOf($attachments->all(), 'Build the page')
        );
        $this->assertSame(
            ['https://files.invalid/new-logo.png'],
            $this->attachmentsOf($attachments->all(), 'Use the other logo')
        );
    }

    public function testSomeoneElsesMessageWaitsForItsOwnTurn(): void
    {
        WorkingNeuronAgentStub::reset(fn () => $this->inbox->push('someone-else', ['message' => 'Not yours']));

        $this->say('Build the page', 'request-1');

        $this->assertInstanceOf(
            ToolResultMessage::class,
            array_last(WorkingNeuronAgentStub::$scripted->secondCallMessages)
        );
        $this->assertSame([['message' => 'Not yours']], array_column($this->inbox->take('someone-else'), 'message'));
    }

    public function testAStoppedTurnLeavesWhatWaitsToTheNextOne(): void
    {
        WorkingNeuronAgentStub::reset(function (): void {
            $this->say('Something else', 'request-2');
            $this->stop()->request();
        });

        $this->say('Build the page', 'request-1');

        $this->assertSame([], WorkingNeuronAgentStub::$scripted->secondCallMessages);
        Event::assertDispatched(
            AgentChatCancelledEvent::class,
            fn (AgentChatCancelledEvent $event): bool => $event->broadcastWith()['request_ids'] === ['request-1']
        );
        $this->assertFalse($this->inbox->isEmpty());
        $this->assertFalse($this->stop()->isRequested());
    }

    /** Pressed as the reply went out: it names a turn that is over. */
    public function testALateStopDoesNotCancelTheNextMessage(): void
    {
        $hold = $this->inbox->hold();
        $this->stop()->request();
        $this->assertTrue($this->stop()->isRequested());
        $hold?->release();

        $this->say('Build the page', 'request-1');

        Event::assertNotDispatched(AgentChatCancelledEvent::class);
        Event::assertDispatched(AgentChatResponseEvent::class);
    }

    public function testAStopWithNothingRunningEndsWithTheNextMessage(): void
    {
        $this->stop()->request();
        $this->assertTrue($this->stop()->isRequested(), 'It still stops a turn that is queued');

        $this->stop()->clearForNewMessage();

        $this->assertFalse($this->stop()->isRequested());
    }

    public function testANewMessageDoesNotUndoTheStopOfTheRunningTurn(): void
    {
        $this->stop()->request();
        $hold = $this->inbox->hold();
        $this->stop()->request();

        $this->stop()->clearForNewMessage();

        $this->assertTrue($this->stop()->isRequested());
        $this->stop()->clear();
        $hold?->release();
    }

    /**
     * @param list<string> $images
     */
    private function say(string $text, string $requestId, array $images = []): void
    {
        new ProcessAgentChatTurnJob(
            app: app(Apps::class),
            agent: $this->agent,
            session: $this->session,
            user: auth()->user(),
            message: $text,
            images: $images,
            requestId: $requestId,
        )->handle();
    }

    private function stop(): AgentTurnCancellationService
    {
        return new AgentTurnCancellationService($this->session->uuid, $this->agent->getId());
    }

    /**
     * @return Collection<int, AgentConversationMessage>
     */
    private function rows(): Collection
    {
        return AgentConversationMessage::query()
            ->whereHas('conversation', fn ($query) => $query->where('title', $this->session->uuid))
            ->get();
    }

    /**
     * @param array<string, list<string>> $rows
     *
     * @return list<string>
     */
    private function attachmentsOf(array $rows, string $text): array
    {
        foreach ($rows as $content => $urls) {
            if (str_contains($content, $text)) {
                return $urls;
            }
        }

        $this->fail("No stored message contains: {$text}");
    }
}
