<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Filesystem\Actions\DispatchFilesystemImportAction;
use Kanvas\Filesystem\Models\FilesystemImports;

/**
 * Queued because a product handler downloads and transforms the whole file before it queues the
 * importer, which is too slow for a request.
 */
class RetryFilesystemImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly FilesystemImports $filesystemImport,
    ) {
        $this->onQueue('imports');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->filesystemImport->app);

        new DispatchFilesystemImportAction($this->filesystemImport)->execute();
    }
}
