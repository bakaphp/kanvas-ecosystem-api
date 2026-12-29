<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'List OneDrive File Versions', category: 'productivity', readOnly: true)]
class ListOneDriveVersionsTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_list_versions';

    protected ?string $description = 'Lists the saved versions of a file in the connected OneDrive, newest '
        . 'first (the first one is the current file), with who saved each and when. Use it to find the version to '
        . 'bring back with onedrive_restore_version.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'path_or_id',
                type: PropertyType::STRING,
                description: 'Path starting with "/" (e.g. "/Informes/ICA 3.docx") or an item id.',
                required: true,
            ),
            $this->driveProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $path_or_id,
        ?string $drive = null
    ): array {
        return $this->attempt(function () use ($path_or_id, $drive) {
            $versions = $this->oneDrive($drive)->listVersions($path_or_id);

            return ['count' => count($versions), 'versions' => $versions];
        });
    }
}
