<?php

declare(strict_types=1);

namespace Kanvas\Event\Programs\Jobs;

use Baka\Traits\KanvasJobsTrait;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Event\Programs\Actions\RebuildProgramProgressAction;
use Kanvas\Event\Programs\Models\Program;

/**
 * Unique until it starts, not until it ends: a burst of registrations collapses into one run, but
 * a registration that lands while a run is reading must still queue the next one. The two never
 * run at once (see middleware()).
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
    public int $maxExceptions = 3;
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

    /**
     * The job that queued behind a running one must not write alongside it: whichever wrote last
     * would win, older snapshot or not. Released, it reads again once the first is done.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping($this->uniqueId())
                ->releaseAfter(self::DELAY_SECONDS)
                ->expireAfter($this->uniqueFor),
        ];
    }

    /**
     * Waiting on the overlap lock counts as an attempt and the worker allows three: a deadline
     * lets the job wait out a long rebuild instead of failing with its change unwritten.
     */
    public function retryUntil(): DateTimeInterface
    {
        return Carbon::now()->addSeconds($this->uniqueFor);
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->program->app);

        new RebuildProgramProgressAction($this->program)->execute();
    }
}
