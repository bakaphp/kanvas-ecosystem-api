<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Concerns;

use Kanvas\Scribe\PdfIngest\Exceptions\UnsupportedDocumentTypeException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;

trait CreatesAiFileAttachments
{
    protected function attachmentForMimeType(string $bytes, string $mimeType): File
    {
        $base64 = base64_encode($bytes);

        return match ($mimeType) {
            'application/pdf' => Document::fromBase64($base64, $mimeType),
            'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif' => Image::fromBase64($base64, $mimeType),
            default => throw new UnsupportedDocumentTypeException($mimeType),
        };
    }
}
