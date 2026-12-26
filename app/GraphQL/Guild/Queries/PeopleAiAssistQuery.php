<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Sessions\Models\Session;

class PeopleAiAssistQuery
{
    public function get(People $people): ?array
    {
        return $this->present(new PeopleAiAssistChannelService()->answeringSession($people));
    }

    /**
     * The `PeopleAiAssist` GraphQL type.
     */
    public function present(?Session $session): ?array
    {
        return $session === null ? null : [
            'agent' => $session->agent,
            'session_id' => $session->uuid,
            'broadcast_channel' => AgentChatBroadcastChannel::nameFor($session->agent, $session->uuid),
            'stream_channel' => AgentChatBroadcastChannel::canStream($session->agent, $session)
                ? AgentChatBroadcastChannel::streamNameFor($session->agent, $session->uuid)
                : null,
            // The in-process agents that stream are the ones that check for a stop between steps.
            'can_stop' => $session->agent->streamsReplies(),
        ];
    }
}
