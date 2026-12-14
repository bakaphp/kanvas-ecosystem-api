<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Override;

/**
 * One live step of a job running for this conversation — a note, a tool call, the end — for the chat
 * to show as it happens. Transient: nothing is stored, the conversation's durable record is the notes
 * the poller posts.
 */
class AgentChatActivityEvent implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(
        protected string $channelName,
        protected int $agentId,
        protected string $sessionId,
        protected int $jobId,
        protected string $kind,
        protected string $text,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'agent_id' => $this->agentId,
            'session_id' => $this->sessionId,
            'job_id' => $this->jobId,
            'kind' => $this->kind,
            'text' => $this->text,
        ];
    }

    #[Override]
    public function broadcastOn(): Channel
    {
        return new Channel($this->channelName);
    }

    public function broadcastAs(): string
    {
        return AgentChatBroadcastChannel::ACTIVITY_EVENT;
    }
}
