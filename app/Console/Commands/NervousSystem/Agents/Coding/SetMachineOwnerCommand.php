<?php

declare(strict_types=1);

namespace App\Console\Commands\NervousSystem\Agents\Coding;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MachineScopeEnum;
use Kanvas\Intelligence\AgentRuntime\Runner\Actions\AssignMachineOwnerAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

class SetMachineOwnerCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:coding:machine-owner
        {--machine= : The kanvas-agent machine id}
        {--agent= : The agent that gets the machine as its own}
        {--accept-admin-account : Allow it although kanvas-agent runs under an administrator account}
        {--off : Take the machine back; its agent stops running commands and new coding jobs there}';

    protected $description = 'Give an agent its own machine: any command or script there, through kanvas-agent.';

    public function handle(): int
    {
        /** @var AgentMachine|null $machine */
        $machine = AgentMachine::query()->where('id', (int) $this->option('machine'))->notDeleted()->first();

        if ($machine === null) {
            $this->error('Pass --machine with the id of a machine enrolled through kanvas-agent.');

            return self::FAILURE;
        }

        $this->overwriteAppService($machine->app);

        if ($this->option('off')) {
            $this->takeBack($machine);
            $this->info(
                $machine->name . ' has no owner now. Jobs already running keep the shell they started with, and the '
                . 'agent\'s files stay on the machine: remove them before giving it to another agent.'
            );

            return self::SUCCESS;
        }

        /** @var Agent|null $agent */
        $agent = Agent::query()
            ->where('id', (int) $this->option('agent'))
            ->fromApp($machine->app)
            ->notDeleted()
            ->first();

        if ($agent === null) {
            $this->error('Pass --agent with the id of an agent in the same app as the machine.');

            return self::FAILURE;
        }

        if (
            $machine->machineScope() === MachineScopeEnum::PERSONAL
            && ! $this->confirm($machine->name . ' was enrolled as a person\'s own computer. Give it to ' . $agent->name . '?')
        ) {
            return self::FAILURE;
        }

        try {
            $account = new AssignMachineOwnerAction(
                machine: $machine,
                agent: $agent,
                acceptAdminAccount: (bool) $this->option('accept-admin-account'),
            )->execute();
        } catch (ValidationException | AgentRuntimeUnreachableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $agent->set(AgentCustomFieldEnum::MACHINE_ID->value, $machine->getId());
        $this->info($agent->name . ' owns ' . $machine->name . ' and works there as "' . $account . '".');

        return self::SUCCESS;
    }

    private function takeBack(AgentMachine $machine): void
    {
        /** @var Agent|null $owner */
        $owner = Agent::query()->where('id', $machine->owner_agent_id)->first();

        $machine->emitLedgerEvent('machine.owner_removed', payload: ['agent_id' => $machine->owner_agent_id]);
        $machine->owner_agent_id = null;
        $machine->saveOrFail();

        if ((int) $owner?->get(AgentCustomFieldEnum::MACHINE_ID->value) === $machine->getId()) {
            $owner->del(AgentCustomFieldEnum::MACHINE_ID->value);
        }
    }
}
