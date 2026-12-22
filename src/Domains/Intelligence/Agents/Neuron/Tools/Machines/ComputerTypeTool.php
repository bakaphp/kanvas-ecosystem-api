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

#[AgentTool(name: 'Computer Type', category: 'machines')]
class ComputerTypeTool extends MachineComputerTool
{
    use TrackByInputs;

    protected string $name = 'computer_type';

    protected ?string $description = 'Type text on a computer. Give x and y of the field (from the last '
        . 'computer_screenshot) to type there: always do that in a web page, where typing into the focus can be '
        . 'refused. Without x and y it types into whatever has the keyboard focus. Use computer_keys for Enter, Tab '
        . 'or shortcuts. Never type a password or a secret.';

    #[Override]
    protected function properties(): array
    {
        return [
            $this->machineProperty(),
            new ToolProperty(
                name: 'text',
                type: PropertyType::STRING,
                description: 'The text to type.',
                required: true,
            ),
            new ToolProperty(
                name: 'x',
                type: PropertyType::INTEGER,
                description: 'Pixels from the left of the last screenshot: the field to type into.',
                required: false,
            ),
            new ToolProperty(
                name: 'y',
                type: PropertyType::INTEGER,
                description: 'Pixels from the top of the last screenshot: the field to type into.',
                required: false,
            ),
            ...$this->consequenceProperties(),
        ];
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    public function __invoke(
        ?int $machine_id = null,
        ?string $text = null,
        ?string $consequence = null,
        ?string $confirmation_token = null,
        ?int $x = null,
        ?int $y = null
    ): array|ToolOutput {
        if ($text === null || $text === '') {
            return $this->invalidArgs('Give the text to type.');
        }

        return $this->act(
            $machine_id,
            array_filter(['text' => $text, 'x' => $x, 'y' => $y], static fn (mixed $value): bool => $value !== null),
            $consequence,
            $confirmation_token,
            fn (MachineComputerService $computer): array => $this->ok($computer->type($text, $x, $y))
        );
    }
}
