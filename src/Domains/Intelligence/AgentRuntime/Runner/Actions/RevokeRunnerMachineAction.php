<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Cuts a machine off: its token stops working on the next call, the agent exits and asks to be enrolled
 * again. The row stays, so the sessions that ran on it keep their history.
 */
class RevokeRunnerMachineAction
{
    public function __construct(
        private readonly AgentMachine $machine,
    ) {
    }

    public function execute(): AgentMachine
    {
        if (! $this->machine->isRunner()) {
            throw new ValidationException('Machine ' . $this->machine->name . ' was not enrolled through kanvas-agent.');
        }

        $this->machine->runner_token_hash = null;
        $this->machine->is_connected = false;
        $this->machine->is_active = false;
        $this->machine->saveOrFail();

        return $this->machine;
    }
}
