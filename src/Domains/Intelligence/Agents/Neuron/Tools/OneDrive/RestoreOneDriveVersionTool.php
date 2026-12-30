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

#[AgentTool(name: 'Restore OneDrive File Version', category: 'productivity')]
class RestoreOneDriveVersionTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_restore_version';

    protected ?string $description = 'Brings back an earlier version of a file in the connected OneDrive. '
        . 'Everything changed since that version leaves the current file, other people\'s changes included, so say '
        . 'which version and confirm with the user first. The replaced content stays in the version history.';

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
                name: 'version_id',
                type: PropertyType::STRING,
                description: 'Version id, as onedrive_list_versions returns it.',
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
        string $version_id,
        ?string $drive = null
    ): array {
        return $this->attempt(fn () => [
            'item' => $this->oneDrive($drive)->restoreVersion($path_or_id, $version_id),
            'restored' => $version_id,
        ]);
    }
}
