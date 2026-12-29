<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineComputerService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Tools\ToolOutput;
use Override;

#[AgentTool(name: 'Computer Screenshot', category: 'machines', readOnly: true)]
class ComputerScreenshotTool extends MachineComputerTool
{
    protected string $name = 'computer_screenshot';

    protected ?string $description = 'See the screen of a computer from list_machines so you can work on it: '
        . 'returns the screen as an image. computer_click and computer_scroll take x and y in THIS image\'s '
        . 'pixels, measured from its top-left corner. Take a new one after every few actions and whenever you are '
        . 'unsure what is showing; '
        . 'describe only what you can see. Needs the desktop worker on that machine.';

    #[Override]
    protected function properties(): array
    {
        return [$this->machineProperty()];
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    public function __invoke(?int $machine_id = null): array|ToolOutput
    {
        return $this->onMachine($machine_id, function (MachineComputerService $computer): ToolOutput {
            $shot = $computer->screenshot();

            return new ToolOutput([
                new TextContent((string) json_encode(
                    $this->ok(['width' => $shot['width'], 'height' => $shot['height']])
                )),
                new ImageContent(base64_encode($shot['image']), SourceType::BASE64, 'image/jpeg'),
            ]);
        });
    }
}
