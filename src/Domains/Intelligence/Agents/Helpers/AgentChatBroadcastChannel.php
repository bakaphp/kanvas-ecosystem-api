<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Helpers;

use Baka\Support\Str;
use Closure;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use NeuronAI\Workflow\Streaming\Channel\PusherChannel;

/**
 * Keyed on the AGENT's tenant, not the caller's — a global agent carries `companies_id = 0`, so a
 * client building this from its own company would subscribe to a channel nobody publishes to.
 * Hence `userChat` returns the finished name rather than letting clients assemble it.
 */
final class AgentChatBroadcastChannel
{
    private const string PREFIX = 'agent-chat-';

    private const string PRIVATE_PREFIX = 'private-';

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
            self::PREFIX . $agent->apps_id . '-' . $agent->companies_id . '-' . $sessionId
        );
    }

    /**
     * Where a turn's pieces are written. An AI Assist answer is about a customer and `nameFor()` can be
     * guessed, so its pieces go on a private channel, opened by AuthorizeAiAssistStreamAction; the ids
     * that end the turn stay on `nameFor()`. Every other chat streams where it announces.
     */
    public static function streamNameFor(Agent $agent, string $sessionId): string
    {
        $name = self::nameFor($agent, $sessionId);

        return SessionChannelService::isAiAssistSessionUuid($sessionId)
            ? Str::sanitizeChannelName(self::PRIVATE_PREFIX . $name)
            : $name;
    }

    /**
     * The AI Assist session a private channel name claims to be of. Only a claim: whoever sent the name
     * has to be checked against that session.
     */
    public static function aiAssistSessionIn(string $channelName): ?string
    {
        $pattern = '/\A' . self::PRIVATE_PREFIX . self::PREFIX . '\d+-\d+-(.+)\z/';

        return preg_match($pattern, $channelName, $matches) === 1
            && SessionChannelService::isAiAssistSessionUuid($matches[1])
                ? $matches[1]
                : null;
    }

    /**
     * Whether this agent, on this server, can write a turn of the session live. A sync queue runs the
     * job inside the request, so the stream would be over before the client learns the channel.
     */
    public static function canStream(Agent $agent, Session $session): bool
    {
        return config('queue.default') !== 'sync'
            && $agent->streamsReplies()
            && self::streamFor($agent, $session->uuid) !== null
            // The uuid picks the channel: an AI Assist session it does not tell apart writes nothing live.
            && $session->isAiAssist() === SessionChannelService::isAiAssistSessionUuid($session->uuid);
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
        $channel = self::streamNameFor($agent, $sessionId);

        return static fn (): PusherChannel => new PusherChannel(
            client: $pusher,
            channel: $channel,
            // A batch waits for its next event, so a tool call would show only once the tool had run.
            batchSize: 1,
        );
    }
}
