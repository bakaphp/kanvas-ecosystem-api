<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use RuntimeException;

#[AgentTool(name: 'Open On Machine', category: 'machines')]
class OpenOnMachineTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'open_on_machine';

    protected ?string $description = 'Open an app, a web address or a file on a computer from list_machines, as if the '
        . 'person double-clicked it. Give app ("Microsoft Word", "Google Chrome"), target (an https:// address or a '
        . 'full path like ~/Documents/report.docx), or both to open the target in that app. macOS machines only. '
        . 'It opens things; it cannot click or type inside them. Take a screenshot afterwards if you need to see '
        . 'the result.';

    /** Opening a page or bringing an app forward repeats in a long task; Neuron's default of 10 is too few. */
    protected ?int $maxRuns = 30;

    public function __construct(
        private readonly Agent $agent,
        private readonly ?Users $personAsking = null,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'machine_id',
                type: PropertyType::INTEGER,
                description: 'The machine_id from list_machines.',
                required: true,
            ),
            new ToolProperty(
                name: 'app',
                type: PropertyType::STRING,
                description: 'The application name as macOS knows it, e.g. "Microsoft Word".',
                required: false,
            ),
            new ToolProperty(
                name: 'target',
                type: PropertyType::STRING,
                description: 'An http(s) address, or a full path on that machine (/… or ~/…).',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $machine_id = null, ?string $app = null, ?string $target = null): array
    {
        $machine = $machine_id === null ? null : MachineDesktopService::machineFor($this->agent, $this->personAsking, $machine_id);

        if ($machine === null) {
            return $this->notFound(
                ['machine_id' => $machine_id],
                'That is not a machine you can use. Call list_machines and use one of its machine_id values.'
            );
        }

        try {
            $result = new MachineDesktopService($machine, $this->commands)->open(Str::trimToNull($app), Str::trimToNull($target));
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        } catch (AgentRuntimeUnreachableException $e) {
            return $this->failed($e->getMessage(), guidance: 'Tell the person the machine is not reachable right now.');
        } catch (RuntimeException $e) {
            report($e);

            return $this->failed('The machine could not run the request: ' . $e->getMessage());
        }

        if ($result['exit_code'] !== 0) {
            return $this->failed(
                'macOS could not open it: ' . ($result['output'] !== '' ? $result['output'] : 'no reason given'),
                guidance: 'Tell the person what failed; an app name must match how macOS names the app.'
            );
        }

        return $this->ok([
            'machine' => $machine->name,
            'opened' => array_filter(['app' => Str::trimToNull($app), 'target' => Str::trimToNull($target)]),
        ]);
    }
}
