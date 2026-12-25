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

#[AgentTool(name: 'Computer Scroll', category: 'machines')]
class ComputerScrollTool extends MachineComputerTool
{
    use TrackByInputs;

    protected string $name = 'computer_scroll';

    protected ?string $description = 'Scroll on a computer at x, y (pixels of the last computer_screenshot) in a '
        . 'direction, by amount steps (about 3 to 10 for a page).';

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
                name: 'direction',
                type: PropertyType::STRING,
                description: 'up, down, left or right.',
                required: true,
                enum: ['up', 'down', 'left', 'right'],
            ),
            new ToolProperty(
                name: 'amount',
                type: PropertyType::INTEGER,
                description: 'Scroll steps, 1 to 50.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    public function __invoke(
        ?int $machine_id = null,
        ?int $x = null,
        ?int $y = null,
        ?string $direction = null,
        ?int $amount = null
    ): array|ToolOutput {
        if ($x === null || $y === null || ! in_array($direction, ['up', 'down', 'left', 'right'], true)) {
            return $this->invalidArgs('Give x, y and a direction (up, down, left or right).');
        }

        $amount ??= 3;

        return $this->act(
            $machine_id,
            ['x' => $x, 'y' => $y, 'direction' => $direction, 'amount' => $amount],
            consequence: null,
            confirmationToken: null,
            use: fn (MachineComputerService $computer): array => $this->ok($computer->scroll($x, $y, $direction, $amount))
        );
    }
}
