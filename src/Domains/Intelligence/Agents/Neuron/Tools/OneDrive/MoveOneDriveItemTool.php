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

#[AgentTool(name: 'Move or Rename OneDrive Item', category: 'productivity')]
class MoveOneDriveItemTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_move_item';

    protected ?string $description = 'Renames a file or folder in the connected OneDrive, moves it to '
        . 'another folder, or both. Only use it when the user asked for it. It never overwrites: `name_conflict` '
        . 'means the folder already has that name.';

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
                description: 'Folder path or id to move it to. Omit to leave it where it is.',
                required: false,
            ),
            new ToolProperty(
                name: 'name',
                type: PropertyType::STRING,
                description: 'New name. Omit to keep it; a file keeps its extension.',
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

            return ['item' => $this->oneDrive($drive)->move($path_or_id, $folder, $name)];
        });
    }
}
