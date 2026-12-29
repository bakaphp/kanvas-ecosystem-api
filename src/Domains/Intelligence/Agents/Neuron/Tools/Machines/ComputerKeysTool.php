<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Computer Keys', category: 'machines')]
class ComputerKeysTool extends MachineComputerTool
{
    use TrackByInputs;

    protected string $name = 'computer_keys';

    protected ?string $description = 'Press a key or a shortcut on a computer: "enter", "tab", "escape", '
        . '"backspace", "cmd+s", "cmd+n", "cmd+a", "shift+tab". Keys joined with "+" are pressed together. On a '
        . 'Mac use cmd, option, control, shift.';

    #[Override]
    protected function properties(): array
    {
        return [
            $this->machineProperty(),
            new ToolProperty(
                name: 'keys',
                type: PropertyType::STRING,
                description: 'e.g. "enter" or "cmd+s".',
                required: true,
            ),
            ...$this->consequenceProperties(),
        ];
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    public function __invoke(
        ?int $machine_id = null,
        ?string $keys = null,
        ?string $consequence = null,
        ?string $confirmation_token = null
    ): array|ToolOutput {
        return $this->act(
            $machine_id,
            ['keys' => (string) $keys],
            $consequence,
            $confirmation_token,
            fn (MachineComputerService $computer): array => $this->ok($computer->keys((string) $keys))
        );
    }
}
