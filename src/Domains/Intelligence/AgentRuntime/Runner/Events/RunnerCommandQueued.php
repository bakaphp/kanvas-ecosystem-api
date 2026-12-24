<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Override;

final class RunnerCommandQueued implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly string $commandId,
    ) {
    }

    #[Override]
    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(RunnerCommandService::channelFor($this->machine));
    }

    public function broadcastAs(): string
    {
        return RunnerCommandService::DOORBELL_EVENT;
    }

    /**
     * @return array<string, string>
     */
    public function broadcastWith(): array
    {
        return ['command_id' => $this->commandId];
    }
}
