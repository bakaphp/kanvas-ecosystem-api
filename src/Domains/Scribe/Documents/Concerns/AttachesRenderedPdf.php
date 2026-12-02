<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Documents\Concerns;

use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\PdfService;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Users\Models\Users;

/**
 * For a PDF service of one document: prints what `render()` returns and files it on the document under the
 * service's `FIELD_NAME`.
 */
trait AttachesRenderedPdf
{
    abstract public function render(): string;

    abstract public function fileName(): string;

    abstract protected function pdfDocument(): BaseModel;

    public function generate(Users $user): Filesystem
    {
        $document = $this->pdfDocument();

        $file = PdfService::htmlToPdf(
            app: $document->app,
            user: $user,
            html: $this->render(),
            fileName: $this->fileName(),
            company: $document->company,
        );

        $document->addFile($file, self::FIELD_NAME);

        return $file;
    }
}
