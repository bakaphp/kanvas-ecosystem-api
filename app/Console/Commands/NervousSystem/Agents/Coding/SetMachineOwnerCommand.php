<?php

declare(strict_types=1);

namespace App\Console\Commands\NervousSystem\Agents\Coding;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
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
        {--agent= : The agent that gets the machine as its own; several agents can have the same one}
        {--accept-admin-account : Allow it although kanvas-agent runs under an administrator account}
        {--off : Take the machine back from --agent, or from every agent without it}';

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
            return $this->takeBack($machine);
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

    private function takeBack(AgentMachine $machine): int
    {
        $agentId = $this->option('agent');
        $owners = Agent::query()
            ->fromApp($machine->app)
            ->where('own_machine_id', $machine->getId())
            ->when($agentId !== null, fn (Builder $query): Builder => $query->where('id', (int) $agentId))
            ->get();

        if ($owners->isEmpty()) {
            $this->error('No agent to take ' . $machine->name . ' back from.');

            return self::FAILURE;
        }

        /** @var Agent $owner */
        foreach ($owners as $owner) {
            $owner->own_machine_id = null;
            $owner->saveOrFail();
            $machine->emitLedgerEvent('machine.owner_removed', payload: ['agent_id' => $owner->getId()]);

            if ((int) $owner->get(AgentCustomFieldEnum::MACHINE_ID->value) === $machine->getId()) {
                $owner->del(AgentCustomFieldEnum::MACHINE_ID->value);
            }
        }

        $this->info(
            $owners->pluck('name')->implode(', ') . ' no longer has ' . $machine->name . '. Jobs already running keep '
            . 'the shell they started with, and the agent\'s files stay on the machine.'
        );

        return self::SUCCESS;
    }
}
