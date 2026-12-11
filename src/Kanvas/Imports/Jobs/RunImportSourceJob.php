<?php

declare(strict_types=1);

namespace Kanvas\Imports\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Imports\Actions\RunImportSourceAction;
use Kanvas\Imports\Models\ImportSource;
use Kanvas\Imports\Models\ImportSourceRun;
use Throwable;

class RunImportSourceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    // Not retried: a partial run already recorded FAILED, and the next scheduled run starts clean.
    public int $tries = 1;
    public int $timeout = 1800;

    // Declared with a default instead of promoted: a job queued by the release before this property
    // existed unserializes without it, and a promoted typed property would be uninitialized there.
    public ?ImportSourceRun $run = null;

    public function __construct(
        public readonly ImportSource $source,
        ?ImportSourceRun $run = null,
    ) {
        $this->run = $run;
        $this->onQueue('imports');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->source->app);

        new RunImportSourceAction($this->source, sourceRun: $this->run)->execute();
    }

    /**
     * A worker killed mid-run (timeout, out of memory) never reaches the action's own catch.
     */
    public function failed(?Throwable $exception): void
    {
        $run = $this->run?->fresh();
        if ($run === null || ! $run->isUnfinished()) {
            return;
        }

        $run->fail($exception?->getMessage() ?? 'The import worker stopped before the run finished');
    }
}
