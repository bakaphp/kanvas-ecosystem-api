<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Events;

use Baka\Support\Str;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Override;

/**
 * Broadcast now, not queued: it is raised from inside the queued notification job, after the row
 * it describes is stored.
 */
class RealtimeNotificationEvent implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(
        public readonly string $channelName,
        public readonly string $eventName,
        public readonly array $payload,
    ) {
    }

    #[Override]
    public function broadcastOn(): Channel
    {
        return new Channel(Str::sanitizeChannelName($this->channelName));
    }

    public function broadcastAs(): string
    {
        return $this->eventName;
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
