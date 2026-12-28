<?php

declare(strict_types=1);

namespace Tests\GraphQL\Intelligence;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\Agents\Actions\Chat\AnswerUserChatMessagesAction;
use Kanvas\Intelligence\Agents\Events\AgentChatFailedEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatResponseEvent;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Agents\Jobs\AnswerThreadInboxJob;
use Kanvas\Intelligence\Agents\Jobs\ProcessAgentChatTurnJob;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionProperty;
use Tests\Intelligence\Agents\Concerns\SwitchesBroadcaster;
use Tests\Stubs\Intelligence\FakeAgentHandler;
use Tests\Stubs\Intelligence\StreamingNeuronAgentStub;
use Tests\TestCase;

/**
 * Async exists because an inline turn is capped at 120s and a fan-out turn 504s through it.
 *
 * Serial: enableAppWideAsync() writes an app setting, which lives in Redis and is shared by every
 * paratest process. tearDown() clears it for the next test here, but a sibling worker running
 * UserAgentChatTest in that window takes the queue path and gets an empty response.
 */
#[Group('serial')]
class UserAgentChatAsyncTest extends TestCase
{
    use DatabaseTransactions;
    use SwitchesBroadcaster;

    protected Agent $agent;
    protected Apps $currentApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $agentType = AgentType::factory()
            ->withAppId($this->currentApp->getId())
            ->create(['handler' => FakeAgentHandler::class]);

        $this->agent = Agent::factory()
            ->withAppId($this->currentApp->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_type_id' => $agentType->getId()]);

        // Also cleared on the way IN: a run killed mid-flight never reaches tearDown, and the
        // leftover setting silently flips the next run's expectations.
        $this->currentApp->del(AppSettingsEnums::AGENT_CHAT_ASYNC->getValue());
    }

    /**
     * DatabaseTransactions does NOT roll back app settings (HashTableTrait, own connection). Leaving
     * this set flips every later chat test to the queue — it reddened the whole userChat suite once.
     */
    protected function tearDown(): void
    {
        $this->currentApp->del(AppSettingsEnums::AGENT_CHAT_ASYNC->getValue());

        parent::tearDown();
    }

    private function enableAppWideAsync(): void
    {
        $this->currentApp->set(AppSettingsEnums::AGENT_CHAT_ASYNC->getValue(), true);

        // App settings round-trip through Redis, which DatabaseTransactions does not manage — assert
        // the write landed so a stale cache fails as "setting did not stick" rather than as a
        // misleading "expected pending, got completed" against the code under test.
        $this->assertTrue(
            (bool) $this->currentApp->get(AppSettingsEnums::AGENT_CHAT_ASYNC->getValue()),
            'agent_chat_async did not persist; the assertions below would be meaningless',
        );
    }

    public function testAsyncInputQueuesTheTurnAndReturnsPending(): void
    {
        Queue::fake();

        $response = $this->chat(['async' => true, 'message' => 'Cross-reference this list']);

        $response->assertSuccessful();
        $this->assertArrayNotHasKey('errors', $response->json(), 'GraphQL errors: ' . $response->getContent());

        $this->assertSame('pending', $response->json('data.aiAgentUserChat.status'));
        $this->assertSame('', $response->json('data.aiAgentUserChat.response'));
        $this->assertNull($response->json('data.aiAgentUserChat.message'));

        $sessionId = $response->json('data.aiAgentUserChat.session_id');
        $this->assertNotEmpty($sessionId, 'The session must exist up front so the client can subscribe to it');

        $this->assertSame(
            AgentChatBroadcastChannel::nameFor($this->agent, $sessionId),
            $response->json('data.aiAgentUserChat.broadcast_channel'),
            'The client must not have to assemble the channel name itself',
        );

        Queue::assertPushed(
            ProcessAgentChatTurnJob::class,
            fn (ProcessAgentChatTurnJob $job): bool => $job->session->uuid === $sessionId
                && $job->agent->getId() === $this->agent->getId()
                && $job->app->getId() === $this->currentApp->getId()
                && str_contains($job->message, 'Cross-reference this list')
                && $job->requestId === $response->json('data.aiAgentUserChat.request_id')
                && $job->queue === 'agent-chat',
        );
    }

    /** The channel is created by the first turn, so only a brand-new session has none to return. */
    public function testPendingTurnOnAnEstablishedSessionStillCarriesTheChannel(): void
    {
        $seed = $this->chat(['message' => 'Turn one, inline']);
        $seed->assertSuccessful();
        $sessionId = $seed->json('data.aiAgentUserChat.session_id');

        Queue::fake();

        $pending = $this->chat([
            'message' => 'Turn two, queued',
            'session_id' => $sessionId,
            'async' => true,
        ]);

        $pending->assertSuccessful();
        $this->assertSame('pending', $pending->json('data.aiAgentUserChat.status'));
        $this->assertNull($pending->json('data.aiAgentUserChat.message'));
        $this->assertSame(
            $seed->json('data.aiAgentUserChat.channel.id'),
            $pending->json('data.aiAgentUserChat.channel.id'),
        );
    }

    public function testSyncIsTheDefaultAndStillReturnsTheReplyInline(): void
    {
        Queue::fake();

        $response = $this->chat(['message' => 'Answer me now']);

        $response->assertSuccessful();
        $this->assertSame('completed', $response->json('data.aiAgentUserChat.status'));
        $this->assertNotEmpty($response->json('data.aiAgentUserChat.response'));
        $this->assertNotNull($response->json('data.aiAgentUserChat.message'));
        $this->assertNotNull($response->json('data.aiAgentUserChat.channel'));

        Queue::assertNotPushed(ProcessAgentChatTurnJob::class);
    }

    public function testAppSettingMakesEveryChatAsync(): void
    {
        Queue::fake();
        $this->enableAppWideAsync();

        $response = $this->chat(['message' => 'App-wide async']);

        $response->assertSuccessful();
        $this->assertSame('pending', $response->json('data.aiAgentUserChat.status'));
        Queue::assertPushed(ProcessAgentChatTurnJob::class);
    }

    public function testExplicitAsyncFalseOverridesTheAppSetting(): void
    {
        Queue::fake();
        $this->enableAppWideAsync();

        $response = $this->chat(['message' => 'Opt this one back out', 'async' => false]);

        $response->assertSuccessful();
        $this->assertSame('completed', $response->json('data.aiAgentUserChat.status'));
        Queue::assertNotPushed(ProcessAgentChatTurnJob::class);
    }

    public function testQueuedJobRunsTheTurnAndPersistsItToTheSessionChannel(): void
    {
        $seed = $this->chat(['message' => 'Turn one, inline']);
        $seed->assertSuccessful();

        $sessionId = $seed->json('data.aiAgentUserChat.session_id');
        $session = Session::where('uuid', $sessionId)->firstOrFail();
        $channel = Channel::find($session->channel_id);
        $this->assertCount(2, $channel->messages()->get());

        new ProcessAgentChatTurnJob(
            app: $this->currentApp,
            agent: $this->agent,
            session: $session,
            user: auth()->user(),
            message: 'Turn two, queued',
        )->handle();

        $this->assertCount(
            4,
            $channel->messages()->get(),
            'The queued turn must persist its prompt + reply on the same channel as the inline one',
        );

        $contents = $channel->messages()
            ->orderBy('messages.id')
            ->get()
            ->map(fn ($message): string => (string) ($message->getMessage()['content'] ?? ''))
            ->all();

        $this->assertContains('Turn two, queued', $contents);
    }

    public function testMessagesSentWhileTheAgentWorksAreAnsweredTogether(): void
    {
        $seed = $this->chat(['message' => 'Turn one, inline']);
        $session = Session::where('uuid', $seed->json('data.aiAgentUserChat.session_id'))->firstOrFail();
        $inbox = new AgentThreadInboxService($session->uuid, $this->agent->getId());
        $hold = $inbox->hold();
        Event::fake([AgentChatResponseEvent::class, AgentChatFailedEvent::class]);

        foreach (['request-1' => 'Find my leads', 'request-2' => 'Only the ones from May'] as $requestId => $text) {
            new ProcessAgentChatTurnJob(
                app: $this->currentApp,
                agent: $this->agent,
                session: $session,
                user: auth()->user(),
                message: $text,
                requestId: $requestId,
            )->handle();
        }

        Event::assertNotDispatched(AgentChatResponseEvent::class);
        Event::assertNotDispatched(AgentChatFailedEvent::class);

        $hold?->release();
        new AnswerThreadInboxJob(
            $this->currentApp,
            $session->uuid,
            $this->agent->getId(),
            AnswerUserChatMessagesAction::class
        )->handle();

        Event::assertDispatchedTimes(AgentChatResponseEvent::class, 1);
        Event::assertDispatched(
            AgentChatResponseEvent::class,
            fn (AgentChatResponseEvent $event): bool => $event->broadcastWith()['request_ids'] === ['request-1', 'request-2']
        );
        $contents = Channel::findOrFail($session->channel_id)
            ->messages()
            ->get()
            ->map(fn (Message $message): string => (string) ($message->getMessage()['content'] ?? ''))
            ->all();
        $this->assertCount(4, $contents);
        $this->assertContains("Find my leads\n\nOnly the ones from May", $contents);
    }

    public function testACodingChatNeverJoinsACommandToAnotherMessage(): void
    {
        $session = Session::where(
            'uuid',
            $this->chat(['message' => 'Turn one, inline'])->json('data.aiAgentUserChat.session_id')
        )->firstOrFail();
        $this->agent->set(CodingChatSettingEnum::MODE->value, true);
        $inbox = new AgentThreadInboxService($session->uuid, $this->agent->getId());
        $hold = $inbox->hold();

        foreach (['Fix the login page', '/stop'] as $text) {
            new ProcessAgentChatTurnJob(
                app: $this->currentApp,
                agent: $this->agent,
                session: $session,
                user: auth()->user(),
                message: $text,
            )->handle();
        }

        $hold?->release();
        $turns = [$inbox->takeNext(), $inbox->takeNext()];

        $this->assertSame(
            [['Fix the login page'], ['/stop']],
            array_map(
                static fn (array $entries): array => array_column(array_column($entries, 'message'), 'message'),
                $turns
            )
        );
    }

    /** Without this a turn longer than the hold lets a second one start beside it. */
    public function testEveryStepOfATurnKeepsItsHoldAlive(): void
    {
        $this->runOnANeuronHandler();
        $seed = $this->chat(['message' => 'Turn one, inline']);
        $sessionId = $seed->json('data.aiAgentUserChat.session_id');
        new AgentThreadInboxService($sessionId, $this->agent->getId())->hold();
        $key = 'kanvas:agent-thread:hold:' . $this->agent->getId() . ':' . $sessionId;
        Redis::connection()->expire($key, 5);

        $this->chat(['message' => 'Turn two', 'session_id' => $sessionId])->assertSuccessful();

        $this->assertGreaterThan(500, Redis::connection()->ttl($key));
    }

    /** A reply too big to ride along is the normal case for fan-out answers, not an edge case. */
    public function testBroadcastCarriesAMessageIdEvenWhenTheResponseIsTooBigToShip(): void
    {
        Event::fake([AgentChatResponseEvent::class]);

        $response = $this->chat(['message' => 'Give me the table']);
        $response->assertSuccessful();

        $sessionId = $response->json('data.aiAgentUserChat.session_id');
        $expectedMessageId = (int) $response->json('data.aiAgentUserChat.message.id');

        Event::assertDispatched(
            AgentChatResponseEvent::class,
            function (AgentChatResponseEvent $event) use ($sessionId, $expectedMessageId): bool {
                $payload = $event->broadcastWith();

                return $payload['session_id'] === $sessionId
                    && $payload['message_id'] === $expectedMessageId;
            },
        );
    }

    public function testOversizedResponseIsDroppedButTheMessageIdSurvives(): void
    {
        $agent = $this->agent;
        $reply = new Message();
        $reply->id = 4242;

        $payload = new AgentChatResponseEvent(
            $agent,
            'session-uuid',
            str_repeat('user prompt ', 800),
            str_repeat('a very long tabular answer ', 800),
            $reply,
        )->broadcastWith();

        $this->assertNull($payload['response'], 'An oversized response is nulled, never truncated');
        $this->assertSame(4242, $payload['message_id'], 'The recovery handle must survive the cap');
    }

    public function testAskingForAStreamQueuesTheTurnAndStreamsIt(): void
    {
        Queue::fake();
        config(['queue.default' => 'redis']);
        $this->useBroadcaster('pusher');
        $this->runOnANeuronHandler();

        $response = $this->chat(['message' => 'Stream this', 'stream' => true, 'async' => false]);

        $response->assertSuccessful();
        $this->assertArrayNotHasKey('errors', $response->json(), 'GraphQL errors: ' . $response->getContent());
        $this->assertSame('pending', $response->json('data.aiAgentUserChat.status'), 'The worker writes a stream');
        $this->assertTrue($response->json('data.aiAgentUserChat.streaming'));
        Queue::assertPushed(ProcessAgentChatTurnJob::class, fn (ProcessAgentChatTurnJob $job): bool => $job->streams);
    }

    public function testATurnNobodyAskedToStreamIsNotStreamed(): void
    {
        Queue::fake();
        $this->useBroadcaster('pusher');
        $this->runOnANeuronHandler();

        $response = $this->chat(['message' => 'Just the answer', 'async' => true]);

        $response->assertSuccessful();
        $this->assertFalse($response->json('data.aiAgentUserChat.streaming'));
        Queue::assertPushed(ProcessAgentChatTurnJob::class, fn (ProcessAgentChatTurnJob $job): bool => ! $job->streams);
    }

    /** Queued with no broadcaster, the reply would never reach the client that asked. */
    public function testAStreamTheServerCannotGiveIsAnsweredAsIfNeverAsked(): void
    {
        Queue::fake();
        $this->useBroadcaster('log');
        $this->runOnANeuronHandler();

        $response = $this->chat(['message' => 'Stream this', 'stream' => true]);

        $response->assertSuccessful();
        $this->assertSame('completed', $response->json('data.aiAgentUserChat.status'));
        $this->assertFalse($response->json('data.aiAgentUserChat.streaming'));
        Queue::assertNotPushed(ProcessAgentChatTurnJob::class);
    }

    /** A sync queue runs the job inside the request: the stream would end before the client knew the channel. */
    public function testAStreamOnASyncQueueIsAnsweredAsIfNeverAsked(): void
    {
        Queue::fake();
        config(['queue.default' => 'sync']);
        $this->useBroadcaster('pusher');
        $this->runOnANeuronHandler();

        $response = $this->chat(['message' => 'Stream this', 'stream' => true, 'async' => false]);

        $response->assertSuccessful();
        $this->assertSame('completed', $response->json('data.aiAgentUserChat.status'));
        $this->assertFalse($response->json('data.aiAgentUserChat.streaming'));
        Queue::assertNotPushed(ProcessAgentChatTurnJob::class);
    }

    /** Coding chat is answered by the factory, not by the Neuron run that holds the stream. */
    public function testACodingChatAgentDoesNotStream(): void
    {
        $this->runOnANeuronHandler();
        $this->assertTrue($this->agent->refresh()->streamsReplies());

        $this->agent->set(CodingChatSettingEnum::MODE->value, true);

        $this->assertFalse($this->agent->streamsReplies());
    }

    /** A runtime or laravel/ai agent answers whole, so `streaming: true` would promise pieces that never come. */
    public function testAStreamTheAgentCannotGiveIsAnsweredAsIfNeverAsked(): void
    {
        Queue::fake();
        $this->useBroadcaster('pusher');

        $response = $this->chat(['message' => 'Stream this', 'stream' => true]);

        $response->assertSuccessful();
        $this->assertSame('completed', $response->json('data.aiAgentUserChat.status'));
        $this->assertFalse($response->json('data.aiAgentUserChat.streaming'));
        Queue::assertNotPushed(ProcessAgentChatTurnJob::class);
    }

    /** A turn queued by the release before `streams` existed has no such property when the worker loads it. */
    public function testATurnQueuedBeforeStreamingExistedStillRuns(): void
    {
        $seed = $this->chat(['message' => 'Turn one, inline']);
        $session = Session::where('uuid', $seed->json('data.aiAgentUserChat.session_id'))->firstOrFail();
        Event::fake([AgentChatResponseEvent::class, AgentChatFailedEvent::class]);

        $job = new ReflectionClass(ProcessAgentChatTurnJob::class)->newInstanceWithoutConstructor();
        foreach (['app' => $this->currentApp, 'agent' => $this->agent, 'session' => $session, 'user' => auth()->user()] as $name => $value) {
            new ReflectionProperty($job, $name)->setValue($job, $value);
        }
        new ReflectionProperty($job, 'message')->setValue($job, 'Turn two, queued by the old release');
        foreach (['images', 'documents', 'attachmentIds'] as $name) {
            new ReflectionProperty($job, $name)->setValue($job, []);
        }
        new ReflectionProperty($job, 'currentLeadId')->setValue($job, null);

        $job->handle();

        Event::assertDispatched(AgentChatResponseEvent::class);
        Event::assertNotDispatched(AgentChatFailedEvent::class);
    }

    public function testQueuedJobIsNeverRetried(): void
    {
        $session = Session::query()->firstOrNew(['uuid' => 'unused']);

        $job = new ProcessAgentChatTurnJob(
            app: $this->currentApp,
            agent: $this->agent,
            session: $session,
            user: new Users(),
            message: 'irrelevant',
        );

        $this->assertSame(
            1,
            $job->tries,
            'A retried turn would replay every tool side effect (leads created, emails sent)',
        );
    }

    private function runOnANeuronHandler(): void
    {
        $type = AgentType::factory()
            ->withAppId($this->currentApp->getId())
            ->create(['provider' => 'neuron', 'handler' => StreamingNeuronAgentStub::class]);

        $this->agent->update(['agent_type_id' => $type->getId()]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function chat(array $input): TestResponse
    {
        return $this->graphQL('
            mutation($input: UserChatInput!) {
                aiAgentUserChat(input: $input) {
                    response
                    session_id
                    status
                    broadcast_channel
                    streaming
                    request_id
                    message { id }
                    channel { id }
                }
            }
        ', [
            'input' => [
                'agent_id' => (string) $this->agent->getId(),
                ...$input,
            ],
        ]);
    }
}
