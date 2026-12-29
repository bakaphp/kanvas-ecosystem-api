<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\EditWordTableAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Exceptions\InvalidToolInputException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Edit OneDrive Word Table', category: 'productivity')]
class EditOneDriveWordTableTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_edit_word_table';

    protected ?string $description = 'Writes cells and adds rows in a table of a .docx in the connected '
        . 'OneDrive, keeping its look. Read the table with onedrive_inspect_word first: rows and columns are '
        . 'numbered from 1 and a merged cell counts as one. New rows look like the row they are added under.';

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
                name: 'table',
                type: PropertyType::INTEGER,
                description: 'Number of the table, from 1, as onedrive_inspect_word lists it.',
                required: true,
            ),
            new ToolProperty(
                name: 'cells',
                type: PropertyType::STRING,
                description: 'JSON list of cells to write, e.g. \'[{"row": 2, "column": 3, "text": "Cumple"}]\'. '
                    . 'The text replaces the whole cell.',
                required: false,
            ),
            new ToolProperty(
                name: 'add_rows',
                type: PropertyType::STRING,
                description: 'JSON list of rows to add, each a list of cell texts, e.g. \'[["Residuos", '
                    . '"Mensual"]]\'.',
                required: false,
            ),
            new ToolProperty(
                name: 'after_row',
                type: PropertyType::INTEGER,
                description: 'Row the new ones go under. Defaults to the last row.',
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
        int $table,
        ?string $cells = null,
        ?string $add_rows = null,
        ?int $after_row = null,
        ?string $drive = null
    ): array {
        return $this->attempt(function () use ($path_or_id, $table, $cells, $add_rows, $after_row, $drive) {
            $changes = $this->decodeObjects(
                $cells,
                'cells',
                required: ['row' => 'integer', 'column' => 'integer', 'text' => 'string'],
            );
            $rows = array_map(
                fn (array $row) => array_map(fn (mixed $value) => is_scalar($value) || $value === null
                    ? (string) $value
                    : throw new InvalidToolInputException('add_rows must hold only text.'), $row),
                $this->decodeRows($add_rows, 'add_rows'),
            );

            if ($changes === [] && $rows === []) {
                throw new InvalidToolInputException('Pass cells, add_rows or both.');
            }

            return new EditWordTableAction(
                $this->oneDrive($drive),
                $path_or_id,
                $table,
                $changes,
                $rows,
                $after_row,
            )->execute();
        });
    }
}
