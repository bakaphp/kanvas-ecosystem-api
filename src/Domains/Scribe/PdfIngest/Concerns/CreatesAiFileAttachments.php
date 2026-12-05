<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Concerns;

use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\Agents\Support\ModelImage;
use Kanvas\Scribe\PdfIngest\Exceptions\UnsupportedDocumentTypeException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use RuntimeException;

/**
 * The file types an accounting document may be, and the attachment each goes out as. An image sent as a
 * Document reaches Bedrock with no format ("Document format is required"); how an image is made one every
 * provider takes is ModelImage's.
 */
trait CreatesAiFileAttachments
{
    public const array SUPPORTED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/heic',
        'image/heif',
    ];

    /**
     * What the model is told the bytes are, read from the bytes. `file_type` is not evidence: a file
     * attached by URL — every email attachment — takes it from the URL's extension, and Gemini answers
     * a mislabelled document with a bare 400 INVALID_ARGUMENT (KANVAS-ECOSYSTEM-6CH).
     */
    protected function resolveMimeType(string $bytes): string
    {
        $mimeType = FilesystemServices::detectMimeTypeFromBytes($bytes);

        if (! in_array($mimeType, self::SUPPORTED_MIME_TYPES, true)) {
            throw new UnsupportedDocumentTypeException($mimeType);
        }

        return $mimeType;
    }

    protected function attachmentForMimeType(string $bytes, string $mimeType): File
    {
        if ($mimeType === 'application/pdf') {
            return Document::fromBase64(base64_encode($bytes), $mimeType);
        }

        return ModelImage::from($bytes, $mimeType)?->toAttachment()
            ?? throw new RuntimeException("The {$mimeType} image does not decode, or does not fit the model.");
    }
}
