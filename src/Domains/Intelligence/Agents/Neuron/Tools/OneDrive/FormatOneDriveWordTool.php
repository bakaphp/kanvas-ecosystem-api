<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\FormatWordDocumentAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Exceptions\InvalidToolInputException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Format OneDrive Word Document', category: 'productivity')]
class FormatOneDriveWordTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    private const array ALIGNMENTS = [
        'left' => 'left',
        'center' => 'center',
        'right' => 'right',
        'justify' => 'both',
    ];

    protected string $name = 'onedrive_format_word';

    protected ?string $description = 'Changes how text looks in a .docx in the connected OneDrive, without '
        . 'changing the words: a style the document already has (headings, lists, captions), alignment, bold and '
        . 'italic. A table of contents only shows a new heading after the user updates it in Word: tell them.';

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
                name: 'changes',
                type: PropertyType::STRING,
                description: 'JSON list, one object per paragraph: `text` (exact text naming one paragraph) and '
                    . 'any of `style` (a name from onedrive_inspect_word), `alignment` ("left", "center", "right", '
                    . '"justify"), `bold`, `italic` (true or false, applied to `text` only), `occurrence` (when '
                    . 'several paragraphs hold the text), e.g. \'[{"text": "2.3 Resultados", "style": "heading '
                    . '2"}]\'.',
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
        string $changes,
        ?string $drive = null
    ): array {
        return $this->attempt(function () use ($path_or_id, $changes, $drive) {
            $list = $this->decodeObjects(
                $changes,
                'changes',
                required: ['text' => 'string'],
                optional: [
                    'occurrence' => 'integer',
                    'style' => 'string',
                    'alignment' => 'string',
                    'bold' => 'boolean',
                    'italic' => 'boolean',
                ],
            );

            foreach ($list as $index => $change) {
                if (array_diff(array_keys($change), ['text', 'occurrence']) === []) {
                    throw new InvalidToolInputException('Each change needs a style, alignment, bold or italic.');
                }

                if (isset($change['alignment'])) {
                    $list[$index]['alignment'] = self::ALIGNMENTS[strtolower($change['alignment'])]
                        ?? throw new InvalidToolInputException('alignment must be "left", "center", "right" or "justify".');
                }
            }

            return new FormatWordDocumentAction($this->oneDrive($drive), $path_or_id, $list)->execute();
        });
    }
}
