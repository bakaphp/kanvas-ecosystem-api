<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineNetworkModeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineRuntimeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\DataTransferObject\RunnerEnrollment;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Registers a machine that kanvas-agent connects from. The plain token is returned once and only its
 * hash is kept, so a leaked database row cannot be replayed as the machine.
 */
class EnrollRunnerMachineAction
{
    public function __construct(
        private readonly RunnerEnrollment $data,
    ) {
    }

    /**
     * @return array{machine: AgentMachine, token: string}
     */
    public function execute(): array
    {
        $token = 'kam_' . Str::random(48);

        $machine = new AgentMachine();
        $machine->apps_id = $this->data->app->getId();
        $machine->companies_id = $this->data->company->getId();
        $machine->users_id = $this->data->user->getId();
        $machine->scope = $this->data->scope->value;
        $machine->name = $this->data->name;
        // The slug is unique across every machine and names repeat ("MacBook Pro"), so it carries a suffix.
        $machine->slug = Str::slug($this->data->name) . '-' . Str::lower(Str::random(6));
        $machine->host = $this->data->hostname;
        $machine->ssh_user = '';
        $machine->ssh_private_key = '';
        $machine->network_mode = MachineNetworkModeEnum::RUNNER->value;
        // A Mac runs opencode as a host process so jobs get Xcode and the Simulator; anything else in a container.
        $machine->runtime = ($this->data->os === 'darwin' ? MachineRuntimeEnum::HOST : MachineRuntimeEnum::CONTAINER)->value;
        $machine->runner_token_hash = AgentMachine::hashRunnerToken($token);
        $machine->runner_agent_version = $this->data->agentVersion;
        $machine->is_active = true;
        $machine->is_connected = false;
        $machine->saveOrFail();

        return ['machine' => $machine, 'token' => $token];
    }
}
