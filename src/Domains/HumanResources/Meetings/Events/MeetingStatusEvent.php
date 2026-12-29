<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Kanvas\HumanResources\Meetings\Events\Enums\MeetingStatusChangeEnum;
use Kanvas\HumanResources\Meetings\Events\Support\MeetingBroadcastChannel;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Override;

/**
 * Tells a client that a meeting moved, so it reads the meeting again instead of polling. It says
 * that something changed and never what was said: no title, no note, no transcript text.
 *
 * Broadcast now: it is raised after the write it describes, mostly from inside a queued job.
 */
class MeetingStatusEvent implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    /** @var list<string> */
    public readonly array $channels;

    /** @var array<string, mixed> */
    public readonly array $payload;

    public function __construct(
        Meeting $meeting,
        public readonly MeetingStatusChangeEnum $change,
    ) {
        $transcript = $meeting->latestTranscript()->first();

        $this->channels = array_values(array_filter([
            MeetingBroadcastChannel::forMeeting($meeting),
            MeetingBroadcastChannel::forOwner($meeting),
        ]));
        $this->payload = [
            'id' => $meeting->getId(),
            'uuid' => $meeting->uuid,
            'status' => $meeting->status->value,
            'change' => $change->value,
            'transcript' => $transcript !== null ? [
                'id' => $transcript->getId(),
                'version' => $transcript->version,
                'status' => $transcript->status->value,
                'error_code' => $transcript->error_code,
            ] : null,
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return list<Channel>
     */
    #[Override]
    public function broadcastOn(): array
    {
        return array_map(static fn (string $name): Channel => new Channel($name), $this->channels);
    }

    public function broadcastAs(): string
    {
        return MeetingBroadcastChannel::STATUS_EVENT;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
