<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Intelligence\Agents\Events\AgentChatCancelledEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatFailedEvent;
use Kanvas\Intelligence\Agents\Events\AgentChatResponseEvent;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Workflow\Streaming\Channel\PusherChannel;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Tests\Intelligence\Agents\Concerns\SwitchesBroadcaster;
use Tests\TestCase;

final class AgentChatBroadcastChannelTest extends TestCase
{
    use SwitchesBroadcaster;

    /** Pusher's allow-list — anything outside it throws `Invalid channel name` at broadcast time. */
    private const string PUSHER_SAFE = '/\A[-a-zA-Z0-9_=@,.;]+\z/';

    public function testNameForAnEmailSessionKeepsThePusherAllowList(): void
    {
        // An inbound Mailgun session id is the email channel slug, so a plus-addressed sender
        // (`ap+caf_=acme-dot-ap@example.com`) reaches this method with its `+` intact.
        $name = AgentChatBroadcastChannel::nameFor(
            $this->makeAgent(),
            'agent-1145-email-ap+caf_=acme-dot-ap-at-example-dot-com-31-9659'
        );

        $this->assertStringNotContainsString('+', $name);
        $this->assertMatchesRegularExpression(self::PUSHER_SAFE, $name);
    }

    public function testNameForKeysOnTheAgentTenantAndSession(): void
    {
        $name = AgentChatBroadcastChannel::nameFor($this->makeAgent(), 'wa-chat-18095551234-31-9659');

        $this->assertSame('agent-chat-31-9659-wa-chat-18095551234-31-9659', $name);
    }

    public function testAStreamGoesOnTheSessionChannelOneEventAtATime(): void
    {
        $this->useBroadcaster('pusher');

        $factory = AgentChatBroadcastChannel::streamFor($this->makeAgent(), 'session-1');

        $this->assertNotNull($factory);
        $channel = $factory();
        $this->assertInstanceOf(PusherChannel::class, $channel);
        $this->assertSame(
            'agent-chat-31-9659-session-1',
            new ReflectionProperty($channel, 'channel')->getValue($channel),
        );
        $this->assertSame(
            1,
            new ReflectionProperty($channel, 'batchSize')->getValue($channel),
            'A batch waits for the next event, so a tool call would show only after the tool ran',
        );
        $this->assertNotSame($factory(), $channel, 'Every segment gets a channel of its own');
    }

    public function testABroadcasterThatIsNotPusherShapedStreamsNothing(): void
    {
        $this->useBroadcaster('log');

        $this->assertNull(AgentChatBroadcastChannel::streamFor($this->makeAgent(), 'session-1'));
    }

    /** The channel is public and its name can be guessed from a lead's or a person's id. */
    #[TestWith(['ai-assist-people-512-31-9659', false])]
    #[TestWith(['ai-assist-512-31-9659', false])]
    #[TestWith(['ai-assist-77-Users-4-31-9659', true])]
    #[TestWith(['wa-chat-18095551234-31-9659', true])]
    public function testAssistResponseCarriesIdsOnly(string $sessionId, bool $carriesText): void
    {
        $reply = new Message();
        $reply->id = 4242;

        $payload = new AgentChatResponseEvent(
            $this->makeAgent(),
            $sessionId,
            'Is she ready to buy?',
            'She asked for a trade-in value.',
            $reply,
        )->broadcastWith();

        $this->assertSame(4242, $payload['message_id']);
        $this->assertSame($sessionId, $payload['session_id']);
        $this->assertSame($carriesText ? 'Is she ready to buy?' : null, $payload['message']);
        $this->assertSame($carriesText ? 'She asked for a trade-in value.' : null, $payload['response']);
    }

    /** Several people can be waiting on one session, each for their own question. */
    public function testAnEndedTurnNamesItsQuestion(): void
    {
        $session = 'ai-assist-people-512-31-9659';

        foreach ([AgentChatFailedEvent::class, AgentChatCancelledEvent::class] as $event) {
            $named = new $event($this->makeAgent(), $session, 4242)->broadcastWith();
            $this->assertSame(4242, $named['question_id']);
            $this->assertSame($session, $named['session_id']);

            $unnamed = new $event($this->makeAgent(), $session)->broadcastWith();
            $this->assertArrayHasKey('question_id', $unnamed);
            $this->assertNull($unnamed['question_id']);
        }
    }

    private function makeAgent(): Agent
    {
        $agent = new Agent();
        $agent->apps_id = 31;
        $agent->companies_id = 9659;

        return $agent;
    }
}
