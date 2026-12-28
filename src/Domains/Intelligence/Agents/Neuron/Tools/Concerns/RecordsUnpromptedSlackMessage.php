<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Connectors\Slack\Services\SlackUnpromptedMessageService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Users\Models\Users;
use Throwable;

trait RecordsUnpromptedSlackMessage
{
    /**
     * Files what the agent sent in the conversation Slack's reply will land in: the turn that answers
     * it is handed what the agent said, and a wake can say "re-read channel N" and find the ask beside
     * the answer. Best-effort: the Slack message is already delivered.
     */
    protected function recordUnpromptedSlackMessage(
        Agent $agent,
        string $slackChannelId,
        string $message,
        ?Users $oneToOneWith,
    ): ?Channel {
        try {
            return new SlackUnpromptedMessageService()->record(
                $agent,
                $slackChannelId,
                $message,
                $oneToOneWith,
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
