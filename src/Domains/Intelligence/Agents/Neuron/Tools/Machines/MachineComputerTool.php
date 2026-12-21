<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Closure;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use RuntimeException;

/**
 * What the computer-use tools share: the machines this agent may use (`MachineDesktopService`), and a
 * failure on the machine read back to the model as a failure, never thrown into the turn.
 */
abstract class MachineComputerTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;

    public function __construct(
        protected readonly Agent $agent,
        protected readonly ?Users $personAsking = null,
        protected readonly ?RunnerCommandService $commands = null,
    ) {
    }

    protected function machineProperty(): ToolProperty
    {
        return new ToolProperty(
            name: 'machine_id',
            type: PropertyType::INTEGER,
            description: 'The machine_id from list_machines.',
            required: true,
        );
    }

    /**
     * @param Closure(MachineComputerService): (array<string, mixed>|ToolOutput) $use
     * @return array<string, mixed>|ToolOutput
     */
    protected function onMachine(?int $machineId, Closure $use): array|ToolOutput
    {
        $machine = $machineId === null
            ? null
            : MachineDesktopService::machineFor($this->agent, $this->personAsking, $machineId);

        if ($machine === null) {
            return $this->notFound(
                ['machine_id' => $machineId],
                'That is not a machine you can use. Call list_machines and use one of its machine_id values.'
            );
        }

        try {
            return $use(new MachineComputerService($machine, $this->commands));
        } catch (ValidationException $e) {
            return $this->failed(
                $e->getMessage(),
                guidance: 'Tell the person what failed before trying anything else.'
            );
        } catch (AgentRuntimeUnreachableException $e) {
            return $this->failed($e->getMessage(), guidance: 'Tell the person the machine is not reachable right now.');
        } catch (RuntimeException $e) {
            // The agent refused the command: no desktop worker on the machine, or it is not running.
            return $this->failed(
                $e->getMessage(),
                guidance: 'The machine cannot be controlled yet. Tell the person; an admin turns the desktop worker on.'
            );
        }
    }
}
