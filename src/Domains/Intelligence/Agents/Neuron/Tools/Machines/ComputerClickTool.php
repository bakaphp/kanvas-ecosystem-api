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

#[AgentTool(name: 'Computer Click', category: 'machines')]
class ComputerClickTool extends MachineComputerTool
{
    use TrackByInputs;

    protected string $name = 'computer_click';

    protected ?string $description = 'Click on a computer\'s screen at x, y: pixels of the last computer_screenshot, '
        . 'from its top-left corner. Click the middle of what you aim at. count 2 double-clicks. Check the result with '
        . 'a new computer_screenshot before the next step that depends on it.';

    #[Override]
    protected function properties(): array
    {
        return [
            $this->machineProperty(),
            new ToolProperty(
                name: 'x',
                type: PropertyType::INTEGER,
                description: 'Pixels from the left of the screenshot.',
                required: true,
            ),
            new ToolProperty(
                name: 'y',
                type: PropertyType::INTEGER,
                description: 'Pixels from the top of the screenshot.',
                required: true,
            ),
            new ToolProperty(
                name: 'button',
                type: PropertyType::STRING,
                description: 'left (default) or right.',
                required: false,
                enum: ['left', 'right'],
            ),
            new ToolProperty(
                name: 'count',
                type: PropertyType::INTEGER,
                description: '1 (default), 2 or 3 clicks.',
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
        ?int $x = null,
        ?int $y = null,
        ?string $button = null,
        ?int $count = null,
        ?string $consequence = null,
        ?string $confirmation_token = null
    ): array|ToolOutput {
        if ($x === null || $y === null) {
            return $this->invalidArgs('Give x and y from the last computer_screenshot.');
        }

        $button = $button === 'right' ? 'right' : 'left';
        $count ??= 1;

        return $this->act(
            $machine_id,
            ['x' => $x, 'y' => $y, 'button' => $button, 'count' => $count],
            $consequence,
            $confirmation_token,
            fn (MachineComputerService $computer): array => $this->ok($computer->click($x, $y, $button, $count))
        );
    }
}
