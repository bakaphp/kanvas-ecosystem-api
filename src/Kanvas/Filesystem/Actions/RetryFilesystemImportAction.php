<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Jobs\RetryFilesystemImportJob;
use Kanvas\Filesystem\Models\FilesystemImports;

class RetryFilesystemImportAction
{
    public function __construct(
        private readonly FilesystemImports $import,
    ) {
    }

    public function execute(): FilesystemImports
    {
        if (! $this->import->isRestartable()) {
            throw new ValidationException('An import sent through the API is retried by sending it again.');
        }

        if (! $this->import->isRetryable()) {
            throw new ValidationException(sprintf(
                'Only a failed import, or one stuck for more than %d hours, can be retried.',
                FilesystemImports::STUCK_AFTER_HOURS
            ));
        }

        $this->import->update([
            'status' => 'pending',
            'results' => null,
            'exception' => null,
            'finished_at' => null,
        ]);

        RetryFilesystemImportJob::dispatch($this->import);

        return $this->import;
    }
}
