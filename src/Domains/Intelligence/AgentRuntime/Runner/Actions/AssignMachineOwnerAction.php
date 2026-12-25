<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;

/**
 * Makes a machine an agent's own, which opens its shell there. The limit on what the agent can then do is
 * the account kanvas-agent runs under, so an administrator account is refused unless it was accepted.
 */
class AssignMachineOwnerAction
{
    private const array ADMIN_GROUPS = ['admin', 'sudo', 'wheel', 'root', 'docker'];

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly Agent $agent,
        private readonly bool $acceptAdminAccount = false,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * @return string the account on the machine that kanvas-agent runs under
     */
    public function execute(): string
    {
        if (! $this->machine->isRunner()) {
            throw new ValidationException('Only a machine enrolled through kanvas-agent can belong to an agent.');
        }

        if (
            $this->machine->apps_id !== $this->agent->apps_id
            || $this->machine->companies_id !== $this->agent->companies_id
        ) {
            throw new ValidationException('The machine and the agent belong to different companies.');
        }

        [$account, $adminGroups] = $this->account();

        if (! $this->acceptAdminAccount && $adminGroups !== []) {
            throw new ValidationException(
                'kanvas-agent runs as ' . $account . ' on ' . $this->machine->name . ', which is an administrator ('
                . implode(', ', $adminGroups) . '). Run it under an account of the agent\'s own.'
            );
        }

        // One assignment at a time per company: an agent owns one machine and a machine has one owner.
        Cache::lock('machine-owner:' . $this->machine->companies_id, 30)->block(
            10,
            fn () => $this->assign($account, $adminGroups)
        );

        return $account;
    }

    /**
     * @param list<string> $adminGroups
     */
    private function assign(string $account, array $adminGroups): void
    {
        $this->machine->refresh();

        if (! $this->machine->is_active) {
            throw new ValidationException($this->machine->name . ' is turned off. Turn it on first.');
        }

        if (! in_array($this->machine->owner_agent_id, [null, $this->agent->getId()], true)) {
            throw new ValidationException($this->machine->name . ' already belongs to another agent.');
        }

        $owned = AgentMachine::ownedBy($this->agent);

        if ($owned !== null && $owned->getId() !== $this->machine->getId()) {
            throw new ValidationException($this->agent->name . ' already owns ' . $owned->name . '.');
        }

        DB::connection('intelligence')->transaction(function () use ($account, $adminGroups): void {
            // A machine turned off keeps its owner, and turning it back on would give this agent two.
            AgentMachine::query()
                ->where('owner_agent_id', $this->agent->getId())
                ->where('id', '!=', $this->machine->getId())
                ->update(['owner_agent_id' => null]);

            $this->machine->owner_agent_id = $this->agent->getId();
            $this->machine->saveOrFail();

            $this->machine->emitLedgerEvent('machine.owner_assigned', payload: [
                'agent_id' => $this->agent->getId(),
                'account' => $account,
                'admin_groups' => $adminGroups,
            ]);
        });
    }

    /**
     * @return array{0: string, 1: list<string>} the account and what makes it an administrator
     */
    private function account(): array
    {
        $output = ($this->commands ?? new RunnerCommandService($this->machine))->shell(
            'echo "account:$(id -un)"; echo "groups:$(id -Gn)"; '
                . 'if sudo -n true >/dev/null 2>&1; then echo "sudo:yes"; else echo "sudo:no"; fi',
            30
        );

        if (preg_match('/^account:(\S+)\ngroups:(\S.*)\nsudo:(yes|no)\s*$/D', $output, $probe) !== 1) {
            throw new ValidationException(
                'Could not read which account kanvas-agent runs under on ' . $this->machine->name . '.'
            );
        }

        [, $account, $groups, $sudo] = $probe;

        return [$account, [
            ...array_values(array_intersect(self::ADMIN_GROUPS, explode(' ', $groups))),
            ...($account === 'root' ? ['root account'] : []),
            ...($sudo === 'yes' ? ['sudo without a password'] : []),
        ]];
    }
}
