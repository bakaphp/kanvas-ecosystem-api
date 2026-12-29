<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\Concerns\EditsOneDriveDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;
use Kanvas\Connectors\Microsoft\OneDrive\Support\DriveItem;
use Kanvas\Filesystem\Services\ImageOptimizerService;

class PlaceWordImagesAction
{
    use EditsOneDriveDocument;

    /** Sharp at the full width of a printed page. */
    private const int MAX_EDGE_PIXELS = 1600;

    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly array $images
    ) {
    }

    /**
     * Pictures are read and shrunk before the document is, so the time between reading it and saving it,
     * when somebody else's change would refuse the save, stays short.
     */
    public function execute(): array
    {
        $images = array_map(
            fn (array $image) => ['jpeg' => $this->jpeg($image['image'])] + $image,
            $this->images
        );

        return [
            'item' => $this->editWord(
                $this->client,
                $this->pathOrId,
                fn (string $bytes) => WordDocument::placeImages($bytes, $images)
            ),
            'images_placed' => count($images),
        ];
    }

    private function jpeg(string $pathOrId): string
    {
        $item = $this->client->getItem($pathOrId);

        if (! DriveItem::isImage($item)) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                '"' . $item['name'] . '" is not a picture (.jpg, .png, .webp, .heic). Nothing was saved.'
            );
        }

        return ImageOptimizerService::shrinkBinaryToJpeg($this->client->download($item)['content'], self::MAX_EDGE_PIXELS)
            ?? throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                '"' . $item['name'] . '" could not be read as a picture. Nothing was saved.'
            );
    }
}
