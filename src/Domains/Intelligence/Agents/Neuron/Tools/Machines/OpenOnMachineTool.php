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
use Kanvas\Intelligence\Agents\Neuron\Tools\Machines\Concerns\ResolvesMachineForTool;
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
    use ResolvesMachineForTool;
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
            $this->machineProperty(),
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
        $machine = $this->machineOrError($machine_id);

        if (is_array($machine)) {
            return $machine;
        }

        try {
            $result = new MachineDesktopService($machine, $this->commands)
                ->open(Str::trimToNull($app), Str::trimToNull($target));
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        } catch (AgentRuntimeUnreachableException $e) {
            return $this->unreachable($e);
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

        return $this->ok(
            [
                'machine' => $machine->name,
                'opened' => array_filter(['app' => Str::trimToNull($app), 'target' => Str::trimToNull($target)]),
                'front_app' => $result['front_app'],
            ],
            guidance: $this->isInFront(Str::trimToNull($app), $result['front_app'])
                ? null
                : $result['front_app'] . ' is in front, not ' . $app . '. Find its window with computer_screenshot, on '
                    . 'every monitor, and click it before you type or press keys.'
        );
    }

    /**
     * macOS shortens some names ("Visual Studio Code" runs as "Code"), so either may hold the other, as whole words:
     * "Code" in front is not Xcode.
     */
    private function isInFront(?string $app, ?string $front): bool
    {
        if ($app === null || $front === null) {
            return true;
        }

        $holds = fn (string $name, string $other): bool => preg_match(
            '/(?<!\w)' . preg_quote($other, '/') . '(?!\w)/iu',
            $name
        ) === 1;

        return $holds($app, $front) || $holds($front, $app);
    }
}
