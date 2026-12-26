<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Kanvas\Intelligence\Sessions\Models\Session;

class PeopleAiAssistQuery
{
    public function get(People $people): ?array
    {
        if (! CreateAIAssistChannelAction::isEnabled($people, $people->app)) {
            return null;
        }

        $channel = new PeopleAiAssistChannelService()->findForPeople($people);

        if ($channel === null) {
            return null;
        }

        $session = Session::query()->answeringOn($channel)->first();
        $agent = $session?->agent;

        if ($agent === null || ! $agent->is_active) {
            return null;
        }

        return [
            'agent' => $agent,
            'session_id' => $session->uuid,
            'broadcast_channel' => AgentChatBroadcastChannel::nameFor($agent, $session->uuid),
        ];
    }
}
