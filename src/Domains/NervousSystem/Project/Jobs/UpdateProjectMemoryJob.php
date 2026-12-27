<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Project\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Project\Actions\UpdateProjectMemoryAction;
use Kanvas\NervousSystem\Project\Models\Project;
use Throwable;

/**
 * Dispatched when a plan closes. A failure is written on the project and not retried: the next plan that
 * closes picks up everything since the last update.
 */
class UpdateProjectMemoryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /** Only waiting for another run on the same project uses these up. */
    public int $tries = 10;

    public int $timeout = 300;

    public function __construct(public readonly Project $project)
    {
        $this->onQueue('agent-runtime');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping((string) $this->project->getId())->releaseAfter(60)->expireAfter(330)];
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->project->app);

        try {
            $summary = new UpdateProjectMemoryAction($this->project)->execute();
        } catch (Throwable $e) {
            report($e);
            $this->project->emitLedgerEvent(
                'project.memory.failed',
                EventStatusEnum::ERROR,
                error: ['message' => $e->getMessage()]
            );

            return;
        }

        if ($summary === null) {
            return;
        }

        $this->project->emitLedgerEvent('project.memory.updated', payload: ['message_id' => $summary->getId()]);

        // One run reads a few plans. The next one takes the rest, or finds nothing and asks no model.
        self::dispatch($this->project)->delay(now()->addMinute());
    }
}
