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

    protected ?string $description = 'Type text on a computer, into whatever has the keyboard focus (click the '
        . 'field or document first). Use computer_keys for Enter, Tab or shortcuts. Never type a password or a secret.';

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
        ?string $confirmation_token = null
    ): array|ToolOutput {
        if ($text === null || $text === '') {
            return $this->invalidArgs('Give the text to type.');
        }

        return $this->act(
            $machine_id,
            ['text' => $text],
            $consequence,
            $confirmation_token,
            fn (MachineComputerService $computer): array => $this->typed($computer->type($text))
        );
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function typed(array $result): array
    {
        $app = $result['typed_into'] ?? null;

        return $this->ok(
            $result,
            guidance: is_string($app)
                ? 'Typed through the Mac\'s keyboard into ' . $app . '. Take a screenshot to check it landed where you meant.'
                : null
        );
    }
}
