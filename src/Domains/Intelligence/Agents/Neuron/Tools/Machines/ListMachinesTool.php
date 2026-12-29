<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\Tool;

#[AgentTool(name: 'List Machines', category: 'machines', readOnly: true)]
class ListMachinesTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;

    protected string $name = 'list_machines';

    protected ?string $description = 'List the computers you can use through kanvas-agent: the company\'s machines and, '
        . 'when the person you are talking to has one, their own. Shows whether each is online, its operating '
        . 'system and what it reported having (browsers, note takers, Xcode). Use it before open_on_machine or '
        . 'take_machine_screenshot to get a machine_id, and when someone asks which computers you can reach.';

    public function __construct(
        private readonly Agent $agent,
        private readonly ?Users $personAsking = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        $machines = array_map(
            $this->describe(...),
            MachineDesktopService::machinesFor($this->agent, $this->personAsking)->all()
        );

        if ($machines === []) {
            return $this->notFound(
                ['machines' => []],
                'No computer is connected for you. Someone installs kanvas-agent on a machine to give you one; '
                    . 'say so instead of offering to try anyway.'
            );
        }

        return $this->ok(['machines' => $machines]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(AgentMachine $machine): array
    {
        $capabilities = $machine->runner_capabilities ?? [];

        return [
            'machine_id' => $machine->getId(),
            'name' => $machine->name,
            'whose' => $machine->machineScope()->value,
            'online' => $machine->isRunnerOnline(),
            'os' => $capabilities['machine']['os'] ?? null,
            'os_version' => $capabilities['machine']['os_version'] ?? null,
            'browsers' => array_column($capabilities['browsers'] ?? [], 'name'),
            'note_takers' => array_column(
                array_filter($capabilities['note_takers'] ?? [], fn (array $app): bool => (bool) ($app['installed'] ?? false)),
                'name'
            ),
            'xcode' => (bool) ($capabilities['xcode']['installed'] ?? false),
        ];
    }
}
