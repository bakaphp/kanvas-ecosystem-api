<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Event\Programs\Actions\RebuildProgramProgressAction;
use Kanvas\Event\Programs\Models\Program;

/**
 * Unique until it starts, not until it ends: a burst of registrations collapses into one run, but
 * a registration that lands while a run is reading must still queue the next one. The two never
 * write at once: the action holds a per-program lock, and the later one waits for it, then reads.
 */
class RebuildProgramProgressJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const int DELAY_SECONDS = 30;

    public int $uniqueFor = 600;

    /** Shorter than the action's lock, wait included: a run is stopped before its lock can expire under it. */
    public int $timeout = 480;

    /** Each try waits LOCK_WAIT_SECONDS for the lock; six outlast a lock left by a worker that died. */
    public int $tries = 6;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Program $program,
    ) {
        $this->onQueue('default');
        $this->delay(self::DELAY_SECONDS);
    }

    public function uniqueId(): string
    {
        return (string) $this->program->getId();
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->program->app);

        new RebuildProgramProgressAction($this->program)->execute();
    }
}
