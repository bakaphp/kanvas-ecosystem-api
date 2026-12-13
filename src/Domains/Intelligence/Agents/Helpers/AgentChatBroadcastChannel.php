<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Helpers;

use Baka\Support\Str;
use Closure;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Kanvas\Intelligence\Agents\Models\Agent;
use NeuronAI\Workflow\Streaming\Channel\PusherChannel;

/**
 * Keyed on the AGENT's tenant, not the caller's — a global agent carries `companies_id = 0`, so a
 * client building this from its own company would subscribe to a channel nobody publishes to.
 * Hence `userChat` returns the finished name rather than letting clients assemble it.
 */
final class AgentChatBroadcastChannel
{
    public const string RESPONSE_EVENT = 'agent.chat.response';
    public const string FAILED_EVENT = 'agent.chat.failed';

    public const string CANCELLED_EVENT = 'agent.chat.cancelled';

    /** A step of a job running for the conversation, as it happens (`AgentChatActivityEvent`). */
    public const string ACTIVITY_EVENT = 'agent.chat.activity';

    /**
     * A session id can be an email-derived channel slug, so it carries characters Pusher rejects.
     * Sanitizing here rather than at the broadcast keeps publisher and subscriber in sync — the
     * `userChat` mutation hands clients the channel name from this same method.
     */
    public static function nameFor(Agent $agent, string $sessionId): string
    {
        return Str::sanitizeChannelName(
            'agent-chat-' . $agent->apps_id . '-' . $agent->companies_id . '-' . $sessionId
        );
    }

    /**
     * Null when the broadcaster is not Pusher-shaped (the pusher and reverb drivers both are): the turn
     * then runs buffered.
     *
     * @return (Closure(): PusherChannel)|null
     */
    public static function streamFor(Agent $agent, string $sessionId): ?Closure
    {
        $broadcaster = Broadcast::connection();

        if (! $broadcaster instanceof PusherBroadcaster) {
            return null;
        }

        $pusher = $broadcaster->getPusher();
        $channel = self::nameFor($agent, $sessionId);

        return static fn (): PusherChannel => new PusherChannel(
            client: $pusher,
            channel: $channel,
            // A batch waits for its next event, so a tool call would show only once the tool had run.
            batchSize: 1,
        );
    }
}
