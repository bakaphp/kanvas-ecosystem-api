<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\PlaceWordImagesAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Concerns\CallsOneDrive;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\Exceptions\InvalidToolInputException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Place Images in OneDrive Word Document', category: 'productivity')]
class PlaceOneDriveWordImagesTool extends Tool
{
    use CallsOneDrive;
    use HasKanvasContext;
    use TrackByInputs;

    private const int MAX_IMAGES = 20;

    protected string $name = 'onedrive_place_word_images';

    protected ?string $description = 'Puts pictures from the connected OneDrive into a .docx there: after a '
        . 'paragraph, centered and with an optional caption, or in the place of a picture the document already has, '
        . 'fitted to its size. Send all the pictures of a document in one call, up to 20. Look at each picture with '
        . 'onedrive_read_document first; never caption one you have not seen. Pictures only go in line with the '
        . 'text.';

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
                name: 'images',
                type: PropertyType::STRING,
                description: 'JSON list, one object per picture: `image` (path or id of the picture file) and '
                    . 'either `after` (exact text naming one paragraph; add `occurrence` when several hold it) or '
                    . '`replace` (number of an existing picture, as onedrive_inspect_word lists them). With '
                    . '`after`, also `caption` and `width_cm` if wanted (default: the full text width). E.g. '
                    . '\'[{"image": "/Fotos/tanque.jpg", "after": "Tanque soterrado", "caption": "Foto 1. '
                    . 'Tanque"}]\'.',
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
        string $images,
        ?string $drive = null
    ): array {
        return $this->attempt(function () use ($path_or_id, $images, $drive) {
            $list = $this->decodeObjects(
                $images,
                'images',
                required: ['image' => 'string'],
                optional: [
                    'after' => 'string',
                    'occurrence' => 'integer',
                    'replace' => 'integer',
                    'caption' => 'string',
                    'width_cm' => 'double',
                ],
            );

            if ($list === [] || count($list) > self::MAX_IMAGES) {
                throw new InvalidToolInputException('images must hold between 1 and ' . self::MAX_IMAGES . ' pictures.');
            }

            foreach ($list as $image) {
                if (isset($image['after']) === isset($image['replace'])) {
                    throw new InvalidToolInputException('Each picture needs either after or replace, not both.');
                }

                if (isset($image['replace']) && (isset($image['caption']) || isset($image['width_cm']))) {
                    throw new InvalidToolInputException(
                        'caption and width_cm only go with after. A replaced picture keeps its size; change its caption '
                        . 'with onedrive_edit_word.'
                    );
                }

                if (isset($image['width_cm']) && $image['width_cm'] <= 0) {
                    throw new InvalidToolInputException('width_cm must be more than 0.');
                }
            }

            return new PlaceWordImagesAction($this->oneDrive($drive), $path_or_id, $list)->execute();
        });
    }
}
