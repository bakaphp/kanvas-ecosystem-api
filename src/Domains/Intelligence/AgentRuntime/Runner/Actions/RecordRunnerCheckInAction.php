<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Actions;

use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * A hello (with what the machine has) or a heartbeat (without). Either one is what keeps the machine
 * online: `isRunnerOnline()` reads `last_ping_at`, and commands to an offline machine fail fast.
 */
class RecordRunnerCheckInAction
{
    /**
     * @param array<string, mixed>|null $capabilities
     */
    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?string $hostname = null,
        private readonly ?string $agentVersion = null,
        private readonly ?array $capabilities = null,
        private readonly ?string $workspaceRoot = null,
    ) {
    }

    public function execute(): AgentMachine
    {
        $this->machine->is_connected = true;
        $this->machine->last_ping_at = now()->toDateTimeString();

        if ($this->hostname !== null) {
            $this->machine->host = $this->hostname;
        }

        if ($this->agentVersion !== null) {
            $this->machine->runner_agent_version = $this->agentVersion;
        }

        if ($this->capabilities !== null) {
            $this->machine->runner_capabilities = $this->capabilities;
        }

        if ($this->workspaceRoot !== null) {
            $this->machine->workspace_root = rtrim($this->workspaceRoot, '/');
        }

        $this->machine->saveOrFail();

        return $this->machine;
    }
}
