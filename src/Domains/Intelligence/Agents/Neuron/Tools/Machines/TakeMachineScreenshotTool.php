<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Machines;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\MachineDesktopService;
use Kanvas\Intelligence\AgentRuntime\Runner\Services\RunnerCommandService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use RuntimeException;
use Throwable;

/**
 * Answers with the image itself so the model sees the screen, and stores it as a company file so the
 * person can open it too. Only the text block counts against the turn's tool-output budget, and the
 * image is not replayed on later turns: history reloads as text.
 */
#[AgentTool(name: 'Take Machine Screenshot', category: 'machines', readOnly: true)]
class TakeMachineScreenshotTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'take_machine_screenshot';

    protected ?string $description = 'Show the PERSON the screen of a computer from list_machines: saves a picture of its '
        . 'main display and returns a link to it. Use it when they ask to see the screen, or once at the end to '
        . 'show a result. While you are working on the screen step by step, use computer_screenshot instead: it '
        . 'is the one made for looking after each action. macOS machines only. Describe only what you can see.';

    /**
     * Found in testing: a browsing task looked at the screen with this tool after every step and ran out
     * at Neuron's default of 10 per turn, uploading a file each time. The description now steers step-by-step
     * looking to computer_screenshot; this still allows a long task that has only this tool.
     */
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
        ];
    }

    /**
     * @return array<string, mixed>|ToolOutput
     */
    public function __invoke(?int $machine_id = null): array|ToolOutput
    {
        $machine = $machine_id === null ? null : MachineDesktopService::machineFor($this->agent, $this->personAsking, $machine_id);

        if ($machine === null) {
            return $this->notFound(
                ['machine_id' => $machine_id],
                'That is not a machine you can use. Call list_machines and use one of its machine_id values.'
            );
        }

        try {
            $image = new MachineDesktopService($machine, $this->commands)->screenshot();
        } catch (ValidationException $e) {
            return $this->failed($e->getMessage(), guidance: 'Tell the person exactly what failed and what they need to allow.');
        } catch (AgentRuntimeUnreachableException $e) {
            return $this->failed($e->getMessage(), guidance: 'Tell the person the machine is not reachable right now.');
        } catch (RuntimeException $e) {
            report($e);

            return $this->failed('The machine could not take the screenshot: ' . $e->getMessage());
        }

        $fileUrl = $this->store($image, $machine->name);

        return new ToolOutput([
            new TextContent((string) json_encode($this->ok(
                ['machine' => $machine->name, 'file_url' => $fileUrl],
                $fileUrl !== null
                    ? 'Give the person the file_url so they can open the screenshot.'
                    : 'The screenshot could not be saved as a file; describe what you see instead.'
            ))),
            new ImageContent(base64_encode($image), SourceType::BASE64, 'image/jpeg'),
        ]);
    }

    /**
     * A failed upload still leaves the model its look at the screen, so it is reported, not returned.
     */
    private function store(string $image, string $machineName): ?string
    {
        try {
            return new FilesystemServices($this->agent->app, $this->agent->company)->createFileSystemFromBase64(
                base64_encode($image),
                'screenshot-' . Str::slug($machineName) . '-' . now()->format('Ymd-His') . '.jpg',
                $this->personAsking ?? $this->agent->user,
            )->url;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
