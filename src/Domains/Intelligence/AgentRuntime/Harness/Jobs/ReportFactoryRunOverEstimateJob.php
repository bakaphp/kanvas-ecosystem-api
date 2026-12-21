<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCost;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCostEstimate;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\FactoryCostService;
use Kanvas\NervousSystem\Plan\Jobs\Traits\AnnouncesPlanOutcome;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Throwable;

/**
 * A run on the factory Mac that costs more than twice its step's estimate is said once, where the work was
 * asked for, as the orchestrator. It is a line, not a wake, and nothing stops the run: whether it goes on is
 * the person's call.
 */
class ReportFactoryRunOverEstimateJob implements ShouldQueue
{
    use AnnouncesPlanOutcome;
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const int TIMES_THE_ESTIMATE = 2;

    /** Long enough that a run is never said twice; a run lasts hours at most. */
    private const int SAID_FOR_SECONDS = 7 * 24 * 3600;

    public function __construct(
        public readonly Plan $stage,
        public readonly int $runId,
        public readonly string $line,
    ) {
    }

    /** Called on every tick of a run. Best-effort: a cost line must never stop the poller. */
    public static function checkRun(AgentTaskSession $run): void
    {
        try {
            $said = 'factory-run-over-estimate:' . $run->getId();

            if (! $run->isTaskRun() || Cache::has($said)) {
                return;
            }

            $costs = new FactoryCostService();
            $stage = $costs->stageOf($run);
            $estimate = $stage !== null ? FactoryCostService::storedEstimate($stage) : null;

            if ($stage === null || $estimate === null) {
                return;
            }

            $step = $costs->stepOf($run);
            $expected = FactoryCostEstimate::storedStepUsd($estimate, $step);
            $spent = $costs->ofRun($run)->usd;

            if ($expected <= 0.0 || $spent <= $expected * self::TIMES_THE_ESTIMATE) {
                return;
            }

            if (! Cache::add($said, true, self::SAID_FOR_SECONDS)) {
                return;
            }

            self::dispatch($stage, $run->getId(), sprintf(
                '⚠️ %s: its %s run on the factory Mac has cost %s so far, more than twice its %s estimate. It keeps '
                    . 'running; tell me if you want it stopped.',
                $stage->title,
                $step === FactoryCostEstimate::DESIGN ? 'design' : 'logic',
                FactoryCost::usdLabel($spent),
                FactoryCost::usdLabel($expected),
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->stage->app);

        $this->alsoPostToOriginConversation(
            $this->stage,
            $this->line,
            'factory-cost',
            mention: false
        );

        $this->stage->emitLedgerEvent('plan.factory_run.over_estimate', payload: [
            'plan_id' => $this->stage->getId(),
            'session_id' => $this->runId,
        ]);
    }
}
