<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\HarnessFactory;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\SessionPostMortemService;
use Throwable;

/**
 * A step that never returns (a wait that can never resolve, a device call that hangs) leaves a run
 * RUNNING while the runtime still answers every poll: the heartbeat stays fresh, so neither the dead-run
 * sweep nor the stalled-task check sees it, and only the time limit would end it, an hour later. Silent
 * past `WEDGED_AFTER_MINUTES`, the step is cut and the agent is told why; no answer within
 * `ANSWER_AFTER_NUDGE_MINUTES` of being told, the run is given up so whoever handed the task over can retry it.
 */
final class RecoverSilentHarnessRunAction
{
    public const string NUDGED_AT = 'silence_nudged_at';

    /** Told its step was cut, a live agent answers within seconds; the next long step starts with a message. */
    public const int ANSWER_AFTER_NUDGE_MINUTES = 5;

    public const string PROMPT = 'Your last step produced nothing for %d minutes, so it was stopped: it was most '
        . 'likely hung, a wait that can never finish or a command that never returns. Never wait inside '
        . '`execute`, it has no timer: run `sleep N` in the shell instead. Check where things stand first, then '
        . 'carry on with your task from where you were.';

    public function __construct(
        private readonly AgentTaskSession $session,
        private readonly HarnessTick $tick,
        private readonly ?AgentHarness $harness = null,
    ) {
    }

    /**
     * Why the run has to end, or null to carry on, nudged or not.
     */
    public function execute(): ?string
    {
        $silent = $this->session->minutesSinceLastMessage();

        if ($silent === null || $silent < SessionPostMortemService::WEDGED_AFTER_MINUTES) {
            return null;
        }

        $nudgedAt = (int) $this->session->get(self::NUDGED_AT);

        if ($nudgedAt > (int) $this->session->last_message_at) {
            $sinceNudge = AgentTaskSession::minutesSince($nudgedAt);

            return $sinceNudge < self::ANSWER_AFTER_NUDGE_MINUTES ? null : sprintf(
                'The agent said nothing for %d minutes, and nothing again in the %d minutes after its hung '
                . 'step was stopped.',
                $silent,
                $sinceNudge,
            );
        }

        $this->nudge($silent);

        return null;
    }

    private function nudge(int $silent): void
    {
        $offset = (int) $this->session->turn_offset;

        // Past the turn being cut, and before the cut: a poll landing between the two must not read the
        // interrupted turn as the run failing.
        $this->session->turn_offset = $this->tick->closedTurns + 1;
        $this->session->saveOrFail();

        try {
            $harness = $this->harness ?? HarnessFactory::forSession($this->session);
            $harness->stop($this->session);
            $harness->ask($this->session, sprintf(self::PROMPT, $silent));
        } catch (Throwable $e) {
            report($e);

            // Nothing was cut, so no interrupted turn is coming: the next real one must still count.
            $this->session->turn_offset = $offset;
            $this->session->saveOrFail();

            return;
        }

        $this->session->set(self::NUDGED_AT, Carbon::now()->getTimestampMs());

        $this->session->task?->emitLedgerEvent('coding.run.silence_recovered', payload: [
            'session_id' => $this->session->getId(),
            'silent_minutes' => $silent,
        ]);
    }
}
