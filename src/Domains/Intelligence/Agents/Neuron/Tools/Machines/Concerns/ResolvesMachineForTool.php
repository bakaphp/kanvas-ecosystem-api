<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines\Concerns;

use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

/**
 * Needs `$agent`, `$personAsking` and `ReportsToolOutcome` on the tool.
 */
trait ResolvesMachineForTool
{
    protected function machineProperty(): ToolProperty
    {
        return new ToolProperty(
            name: 'machine_id',
            type: PropertyType::INTEGER,
            description: 'The machine_id from list_machines.',
            required: true,
        );
    }

    protected function displayProperty(string $whenOmitted): ToolProperty
    {
        return new ToolProperty(
            name: 'display',
            type: PropertyType::INTEGER,
            description: 'Which monitor, on a computer with more than one: 1 is the main one. Omitted, '
                . $whenOmitted . '.',
            required: false,
        );
    }

    /**
     * @return AgentMachine|array<string, mixed>
     */
    protected function machineOrError(?int $machineId): AgentMachine|array
    {
        $machine = $machineId !== null
            ? MachineDesktopService::machineFor($this->agent, $this->personAsking, $machineId)
            : null;

        return $machine ?? $this->notFound(
            ['machine_id' => $machineId],
            'That is not a machine you can use. Call list_machines and use one of its machine_id values.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function unreachable(AgentRuntimeUnreachableException $e): array
    {
        return $this->failed($e->getMessage(), guidance: 'Tell the person the machine is not reachable right now.');
    }
}
