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

#[AgentTool(name: 'Copy OneDrive Item', category: 'productivity')]
class CopyOneDriveItemTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_copy_item';

    protected ?string $description = 'Copies a file or folder in the connected OneDrive, e.g. last '
        . 'period\'s report as the start of the new one. The original is not touched. It never overwrites: '
        . '`name_conflict` means the folder already has that name. Pass `name` when copying into the same folder.';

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
            new ToolProperty(
                name: 'folder',
                type: PropertyType::STRING,
                description: 'Folder path or id to copy into. Defaults to the folder it is in.',
                required: false,
            ),
            new ToolProperty(
                name: 'name',
                type: PropertyType::STRING,
                description: 'Name of the copy. Defaults to the same name; a file keeps its extension.',
                required: false,
            ),
            $this->driveProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $path_or_id,
        ?string $folder = null,
        ?string $name = null,
        ?string $drive = null
    ): array {
        return $this->attempt(function () use ($path_or_id, $folder, $name, $drive) {
            [$folder, $name] = $this->destination($folder, $name);
            $copy = $this->oneDrive($drive)->copy($path_or_id, $folder, $name);

            return $copy !== null ? ['status' => 'completed', 'item' => $copy] : [
                'status' => 'in_progress',
                'message' => 'OneDrive is still copying it. List the folder in a moment to see it; do not copy it again.',
            ];
        });
    }
}
