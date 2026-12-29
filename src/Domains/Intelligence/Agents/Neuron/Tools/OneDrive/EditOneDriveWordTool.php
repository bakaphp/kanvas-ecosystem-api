<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\EditWordDocumentAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Exceptions\InvalidToolInputException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Edit OneDrive Word Document', category: 'productivity')]
class EditOneDriveWordTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'onedrive_edit_word';

    protected ?string $description = 'Edits the text of a .docx document in the connected OneDrive: replaces text '
        . '(headers and footers included), inserts paragraphs after another one, and appends paragraphs at the end. '
        . 'Read the document to the end first, or check each text with onedrive_inspect_word. A replacement is refused '
        . 'with `match_count_mismatch`, and nothing is saved, when the text is found more or fewer times than expected: '
        . 'look at the places listed, then use a longer text or pass `expected_matches`. `file_changed` means the file '
        . 'was modified meanwhile: read it again before retrying. Earlier content can be brought back with '
        . 'onedrive_restore_version.';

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
                name: 'replacements',
                type: PropertyType::STRING,
                description: 'JSON object mapping the text to find to its replacement, e.g. '
                    . '\'{"Fecha: 2025": "Fecha: 2026"}\'. Each text must be found exactly once unless '
                    . '`expected_matches` says otherwise.',
                required: false,
            ),
            new ToolProperty(
                name: 'expected_matches',
                type: PropertyType::STRING,
                description: 'JSON object with how many times a text in `replacements` is found, when it is not once and '
                    . 'every one must change, e.g. \'{"Fecha: 2025": 3}\'.',
                required: false,
            ),
            new ToolProperty(
                name: 'insert_after',
                type: PropertyType::STRING,
                description: 'JSON list of insertions: `after` (exact text naming one paragraph; the table of contents '
                    . 'does not count), `paragraphs` (list of text), and optionally `style` (a name from '
                    . 'onedrive_inspect_word; by default it looks like the text around it) and `occurrence` (when several '
                    . 'paragraphs hold the text), e.g. \'[{"after": "2.3 Resultados", "paragraphs": ["Primer parrafo"]}]\'.',
                required: false,
            ),
            new ToolProperty(
                name: 'append_paragraphs',
                type: PropertyType::STRING,
                description: 'JSON list of paragraphs to add at the end, e.g. \'["Primer parrafo", "Segundo parrafo"]\'.',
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
        ?string $replacements = null,
        ?string $append_paragraphs = null,
        ?string $drive = null,
        ?string $expected_matches = null,
        ?string $insert_after = null
    ): array {
        return $this->attempt(function () use (
            $path_or_id,
            $replacements,
            $append_paragraphs,
            $drive,
            $expected_matches,
            $insert_after
        ) {
            $replacementMap = $this->decodeStringMap($replacements, 'replacements');
            $paragraphs = $this->decodeStringList($append_paragraphs, 'append_paragraphs');
            $expected = $this->decodeJson($expected_matches, 'expected_matches');
            $insertions = $this->decodeObjects(
                $insert_after,
                'insert_after',
                required: ['after' => 'string', 'paragraphs' => 'list'],
                optional: ['style' => 'string', 'occurrence' => 'integer'],
            );

            $areCounts = array_all($expected, fn (mixed $count) => is_int($count));

            if (! $areCounts || array_diff_key($expected, $replacementMap) !== []) {
                throw new InvalidToolInputException(
                    'expected_matches must be a JSON object from texts in replacements to how many times each is found.'
                );
            }

            return new EditWordDocumentAction(
                $this->oneDrive($drive),
                $path_or_id,
                $replacementMap,
                $paragraphs,
                insertions: $insertions,
                expectedMatches: $expected,
            )->execute();
        });
    }
}
