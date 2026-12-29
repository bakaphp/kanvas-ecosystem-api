<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Baka\Support\Str;
use Kanvas\Connectors\Microsoft\OneDrive\Actions\InspectWordDocumentAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Inspect OneDrive Word Document', category: 'productivity', readOnly: true)]
class InspectOneDriveWordTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_inspect_word';

    protected ?string $description = 'Looks inside a .docx before editing it. With `text`: every place that '
        . 'text is found, headers, footers and table of contents included, with the words around it and the '
        . '`occurrence` number the editing tools take. With `table`: that table cell by cell, with row numbers. '
        . 'With neither: the numbered tables and pictures, and the styles the document has. Use it before a '
        . 'replacement or an insertion to see exactly what will change.';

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
                description: 'Path starting with "/" (e.g. "/Documentos/contrato.docx") or an item id.',
                required: true,
            ),
            new ToolProperty(
                name: 'text',
                type: PropertyType::STRING,
                description: 'Exact text to look for.',
                required: false,
            ),
            new ToolProperty(
                name: 'table',
                type: PropertyType::INTEGER,
                description: 'Number of the table to read, from 1.',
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
        ?string $text = null,
        ?int $table = null,
        ?string $drive = null
    ): array {
        return $this->attempt(fn () => new InspectWordDocumentAction(
            $this->oneDrive($drive),
            $path_or_id,
            Str::trimToNull($text) === null ? null : $text,
            $table,
        )->execute());
    }
}
