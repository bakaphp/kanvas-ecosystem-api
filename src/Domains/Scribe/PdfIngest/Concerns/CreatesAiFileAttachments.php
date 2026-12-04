<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Concerns;

use Baka\Support\TempFile;
use Illuminate\Support\Facades\File as LocalFile;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Filesystem\Services\ImageConversionService;
use Kanvas\Scribe\PdfIngest\Exceptions\UnsupportedDocumentTypeException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;

/**
 * An image sent as a Document reaches Bedrock as a document block with no format, which it rejects, so
 * each type goes out as its own attachment kind. Bedrock, Anthropic and OpenAI also refuse HEIC/HEIF (an
 * iPhone's default photo) and that refusal is not one the provider fallback retries, so those are sent
 * as JPEG, which every provider reads.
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
        return match ($mimeType) {
            'application/pdf' => Document::fromBase64(base64_encode($bytes), $mimeType),
            'image/jpeg', 'image/png', 'image/webp' => Image::fromBase64(base64_encode($bytes), $mimeType),
            'image/heic', 'image/heif' => Image::fromBase64(base64_encode($this->heicAsJpeg($bytes)), 'image/jpeg'),
            default => throw new UnsupportedDocumentTypeException($mimeType),
        };
    }

    private function heicAsJpeg(string $bytes): string
    {
        return TempFile::using(
            function (string $source) use ($bytes): string {
                LocalFile::put($source, $bytes);
                $converted = ImageConversionService::convertImage($source, 'jpg');

                try {
                    return LocalFile::get($converted);
                } finally {
                    TempFile::delete($converted);
                }
            },
            'heic'
        );
    }
}
