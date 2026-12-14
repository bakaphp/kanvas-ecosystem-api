<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Actions;

use Kanvas\Filesystem\Models\FilesystemImports;
use Kanvas\Inventory\Products\Actions\ImportProductFromFilesystemAction;
use Throwable;

/**
 * Starts the importer for an import row: on creation (the observer) and on retry. A handler that
 * throws before its job is queued marks the row failed, or it would sit on `pending` forever.
 */
class DispatchFilesystemImportAction
{
    public function __construct(
        private readonly FilesystemImports $import,
    ) {
    }

    public function execute(): void
    {
        $handler = $this->handler();
        if ($handler === null) {
            return;
        }

        try {
            $handler->execute();
        } catch (Throwable $exception) {
            $this->import->markFailed($exception->getMessage());

            throw $exception;
        }

        if ($this->import->extra['deleteAfterUse'] ?? false) {
            $this->import->filesystemMapper?->softdelete();
        }
    }

    /**
     * Null for a JSONL spool (no mapper): the resolver that wrote it dispatches its own job.
     */
    private function handler(): ?object
    {
        if ($this->import->filesystem_mapper_id === null && isset($this->import->extra['inline_product_import'])) {
            return app(ImportProductFromFilesystemAction::class, ['filesystemImports' => $this->import]);
        }

        if (! $this->import->filesystemMapper) {
            return null;
        }

        $className = $this->import->filesystemMapper->systemModule->model_name;

        return $className::getImportHandler($this->import);
    }
}
