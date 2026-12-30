<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Notifications;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Notifications\Notification;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Override;

class AgentReplyNotification extends Notification
{
    public function __construct(
        protected Message $reply,
        protected Agent $agent,
        ?Users $fromUser = null,
    ) {
        // A global agent has no company of its own; its reply is still filed under one.
        $this->company = $this->agent->company ?? $reply->company;

        parent::__construct($reply, [
            'app' => $reply->app,
            'company' => $this->company,
            'fromUser' => $fromUser,
        ]);

        // Scalar-only fields so they survive the Expo data filter (NotificationExpoTrait
        // drops every non-scalar) and are available for deep-linking in the mobile app.
        $this->setData([
            'type' => 'agent_reply',
            'message_id' => (int) $this->reply->getId(),
            'agent_id' => (int) $this->agent->getId(),
            'session_id' => (string) ($this->reply->getMessage()['session_id'] ?? ''),
            'agent_name' => $this->agent->name,
            'company' => $this->company->name,
            'company_id' => $this->company->getId(),
            'company_uuid' => $this->company->uuid,
        ]);

        $this->channels = ['push', 'expo'];
    }

    #[Override]
    public function getNotificationTitle(): string
    {
        return $this->agent->name;
    }

    #[Override]
    protected function getPushTemplate(): string
    {
        return json_encode([
            'title' => $this->agent->name,
            'message' => Str::limit($this->replyContent(), 140),
            'subtitle' => null,
            'data' => [
                'message_id' => (int) $this->reply->getId(),
                'agent_id' => (int) $this->agent->getId(),
                'agent_name' => $this->agent->name,
                'company' => $this->company->name,
                'company_id' => $this->company->getId(),
                'company_uuid' => $this->company->uuid,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function replyContent(): string
    {
        return (string) ($this->reply->getMessage()['content'] ?? '');
    }
}
