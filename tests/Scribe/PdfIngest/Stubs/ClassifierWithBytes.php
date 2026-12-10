<?php

declare(strict_types=1);

namespace Tests\Scribe\PdfIngest\Stubs;

use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Scribe\PdfIngest\Services\GeminiPdfClassifierService;
use Laravel\Ai\Files\File;

/**
 * The real classifier with the download taken out: everything after the bytes runs as in production.
 */
class ClassifierWithBytes extends GeminiPdfClassifierService
{
    public function __construct(private readonly string $bytes)
    {
        parent::__construct();
    }

    public function mimeFor(string $bytes): string
    {
        return $this->resolveMimeType($bytes);
    }

    public function attachmentFor(string $bytes, string $mimeType): File
    {
        return $this->attachmentForMimeType($bytes, $mimeType);
    }

    protected function fetchPdfBytes(Filesystem $pdf): string
    {
        return $this->bytes;
    }
}
