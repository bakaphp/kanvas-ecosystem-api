<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\DailyLearning\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\DailyLearning\Actions\SummarizeAgentDailyLearningAction;
use Throwable;

/**
 * The date travels as ISO-8601 for queue serialization. A single attempt avoids
 * paying for another LLM call when a later persistence or runtime push fails.
 */
class SummarizeAgentDailyLearningJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        protected readonly Agent $agent,
        protected readonly Apps $app,
        protected readonly Companies $company,
        protected readonly string $cycleDateIso,
        protected readonly bool $dryRun = false,
        protected readonly bool $skipPush = false,
        protected readonly ?string $model = null,
    ) {
        $this->onQueue('agent-runtime');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);
        $cycleDate = Carbon::parse($this->cycleDateIso);

        try {
            new SummarizeAgentDailyLearningAction(
                $this->agent,
                $this->app,
                $this->company,
                $cycleDate,
                $this->dryRun,
                $this->skipPush,
                $this->model,
            )->execute();
        } catch (Throwable $e) {
            // Don't bounce the whole sweep on one agent's failure. The
            // action's persist/ledger paths already log; only surface the
            // catch-all here for cases that bubble past those.
            report($e);
        }
    }
}
