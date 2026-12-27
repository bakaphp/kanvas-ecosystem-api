<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Slack\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Override;

/**
 * One Slack reply for everything a person wrote in the same place while the agent was busy.
 */
final class AnswerSlackMessagesAction implements AnswersThreadInbox
{
    #[Override]
    public function answer(
        Apps $app,
        array $messages,
        bool $yieldsToRunningTurn,
        RunningTurnInboxService $inbox
    ): array {
        $first = $messages[0];
        $ids = array_map(intval(...), array_column($messages, 'message_id'));
        sort($ids);

        return new AgentChannelResponderAction(
            Channel::getById((int) $first['channel_id'], $app),
            Message::getById($ids[0], $app),
            Agent::getById((int) $first['agent_id'], $app),
            Session::getById((int) $first['session_id'], $app),
        )->execute([
            'burst_message_ids' => array_slice($ids, 1),
            'yields_to_running_turn' => $yieldsToRunningTurn,
            'inbox' => $inbox,
        ]);
    }

    #[Override]
    public function promptFrom(Apps $app, array $messages): InboundPrompt
    {
        return AgentChannelResponderAction::promptFrom(
            Message::query()
                ->fromApp($app)
                ->notDeleted()
                ->whereIn('id', array_column($messages, 'message_id'))
                ->orderBy('id')
                ->get()
        );
    }
}
