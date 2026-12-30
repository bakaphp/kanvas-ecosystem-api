<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\ReadOneDriveDocumentAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Read OneDrive Document', category: 'productivity')]
class ReadOneDriveDocumentTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_read_document';

    protected ?string $description = 'Reads a document from the connected OneDrive and returns its content. '
        . 'Can read .docx, .xlsx, .pdf, .pptx, .txt, .csv and .md files (not legacy .doc or .ppt) and describe .jpg, '
        . '.png, .webp and .heic pictures. Word, PDF, PowerPoint and text files return text; slides are headed '
        . '"# Slide N", and a scanned PDF is read from its page images and comes with a `note` saying so. A long '
        . 'document comes in parts: while `truncated` is true, call again with `offset` set to `next_offset`. Never '
        . 'say what a document does or does not contain before reading it to the end; if you stop earlier, say how far '
        . 'you read. '
        . 'Excel files return rows of cells, at most 500 rows and 50 columns per read (`truncated` is true when more '
        . 'exist: read a narrower range). Excel dates come back as serial numbers (e.g. 45000), not formatted dates.';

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
                description: 'Path starting with "/" (e.g. "/Documentos/contrato.docx") or an item id returned by '
                    . 'search/list.',
                required: true,
            ),
            new ToolProperty(
                name: 'sheet',
                type: PropertyType::STRING,
                description: 'Excel only: sheet name to read. Defaults to the first sheet.',
                required: false,
            ),
            new ToolProperty(
                name: 'range',
                type: PropertyType::STRING,
                description: 'Excel only: A1 range to read, e.g. "A1:D20". Defaults to the whole sheet.',
                required: false,
            ),
            new ToolProperty(
                name: 'offset',
                type: PropertyType::INTEGER,
                description: 'Where to continue a long document: the `next_offset` of the previous call. Not for Excel.',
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
        ?string $sheet = null,
        ?string $range = null,
        ?string $drive = null,
        ?int $offset = null
    ): array {
        return $this->attempt(fn () => new ReadOneDriveDocumentAction(
            $this->oneDrive($drive),
            $path_or_id,
            $sheet,
            $range,
            $this->actingAgent,
            max(0, (int) $offset),
        )->execute());
    }
}
