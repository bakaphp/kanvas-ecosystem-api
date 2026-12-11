<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Imports\Fakes;

use Kanvas\Filesystem\Models\FilesystemImports;
use RuntimeException;

/**
 * Stands in for a model whose import handler throws before it queues its importer.
 */
class FailingImportModel
{
    public static function getImportHandler(FilesystemImports $filesystemImport): object
    {
        return new class () {
            public function execute(): void
            {
                throw new RuntimeException('The feed could not be read');
            }
        };
    }
}
