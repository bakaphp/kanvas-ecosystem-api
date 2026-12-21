<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryRunPhaseEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * The steps a factory task run has taken, kept on the run so a board can show them. A poll sees only
 * the latest step of its tick, so this is the only place that says what a run did a minute ago, and
 * how far it got.
 *
 * Kept as a custom field on the run: a short rolling list is all a person watching needs, and the
 * run's chat transcript stays the full record.
 */
final class FactoryRunProgress
{
    public const string FIELD = 'factory_run_progress';

    /** The board shows the last few; twenty is enough to open "View logs" on without growing a row forever. */
    public const int STEPS_KEPT = 20;

    /**
     * @param list<array{at: string, text: string}> $steps oldest first
     */
    private function __construct(
        public readonly ?FactoryRunPhaseEnum $reached,
        public readonly array $steps,
    ) {
    }

    public static function of(AgentTaskSession $run): self
    {
        $stored = $run->get(self::FIELD);
        $stored = is_array($stored) ? $stored : [];
        $steps = array_values(array_filter(
            is_array($stored['steps'] ?? null) ? $stored['steps'] : [],
            static fn (mixed $step): bool => is_array($step)
                && is_string($step['at'] ?? null)
                && is_string($step['text'] ?? null),
        ));

        return new self(FactoryRunPhaseEnum::tryFrom((string) ($stored['reached'] ?? '')), $steps);
    }

    /**
     * Saved only when the step changed: a poll every minute on one long build is one line, not ten.
     */
    public static function record(AgentTaskSession $run, ?string $step): void
    {
        $step = Str::trimToNull($step);

        if ($step === null) {
            return;
        }

        $progress = self::of($run);
        $last = $progress->steps === [] ? null : $progress->steps[array_key_last($progress->steps)];

        if ($last !== null && $last['text'] === $step) {
            return;
        }

        $steps = array_slice(
            [...$progress->steps, ['at' => Carbon::now()->toIso8601String(), 'text' => $step]],
            -self::STEPS_KEPT
        );

        $run->set(self::FIELD, [
            'reached' => FactoryRunPhaseEnum::furthest($progress->reached, FactoryRunPhaseEnum::ofStep($step))?->value,
            'steps' => $steps,
        ]);
    }

    /**
     * A live run still getting onto the Mac is in its launch stage; once opencode answers, it is working
     * or testing as far as its steps went. A run that ended is closed.
     */
    public function phase(AgentTaskSession $run): FactoryRunPhaseEnum
    {
        if (! $run->isLive()) {
            return FactoryRunPhaseEnum::CLOSED;
        }

        $stage = $run->launchStage();

        if ($stage !== null) {
            return FactoryRunPhaseEnum::ofLaunchStage($stage);
        }

        return $this->workPhase($run, before: FactoryRunPhaseEnum::STARTING_OPENCODE);
    }

    /**
     * How far a run that ended got before it closed. Closing clears the launch stage, so a run that never
     * had opencode answering is only known to have stopped before the work began.
     */
    public function lastPhaseBeforeClosing(AgentTaskSession $run): FactoryRunPhaseEnum
    {
        return $this->workPhase($run, before: FactoryRunPhaseEnum::OPENING_FOLDER);
    }

    /** Once opencode answers, a run is as far as its steps went; before that, `$before`. */
    private function workPhase(AgentTaskSession $run, FactoryRunPhaseEnum $before): FactoryRunPhaseEnum
    {
        return $run->isProvisioned() ? ($this->reached ?? FactoryRunPhaseEnum::WORKING) : $before;
    }
}
