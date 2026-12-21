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
 *
 * An `execute` call is cut sooner, at `HUNG_EXECUTE_MINUTES`: a device call there returns in seconds, and one
 * still running after minutes is a wait that can never resolve (`await new Promise(() => {})`), which the
 * agent writes despite its rules saying not to.
 */
final class RecoverSilentHarnessRunAction
{
    public const string NUDGED_AT = 'silence_nudged_at';

    /** Told its step was cut, a live agent answers within seconds; the next long step starts with a message. */
    public const int ANSWER_AFTER_NUDGE_MINUTES = 5;

    /** The code-mode tool the device calls run in; it has no timer, so nothing inside it can wait. */
    public const string EXECUTE_TOOL = 'execute';

    public const int HUNG_EXECUTE_MINUTES = 3;

    public const string HUNG_EXECUTE_PROMPT = 'Your `execute` call ran for %d minutes and was stopped: it could '
        . 'never finish. `execute` has no timer, so any wait inside it (`await new Promise(...)`, a loop waiting '
        . 'for the screen) never returns. To wait, run `sleep N` in the shell, at most 60 seconds, then look again. '
        . 'Check where things stand first, then carry on with your task from where you were.';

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
        $nudgedAt = self::unansweredNudgeAt($this->session);

        // Checked before the silence below: a cut `execute` leaves no running tool and only minutes of
        // silence, and the run still has just these minutes to answer.
        if ($nudgedAt !== null) {
            $sinceNudge = AgentTaskSession::minutesSince($nudgedAt);

            return $sinceNudge < self::ANSWER_AFTER_NUDGE_MINUTES ? null : sprintf(
                'The agent said nothing for %d minutes, and nothing again in the %d minutes after its hung '
                . 'step was stopped.',
                (int) $silent,
                $sinceNudge,
            );
        }

        $hungExecute = $this->tick->minutesRunning(self::EXECUTE_TOOL);
        $hung = $hungExecute !== null && $hungExecute >= self::HUNG_EXECUTE_MINUTES;

        if (! $hung && ($silent === null || $silent < SessionPostMortemService::WEDGED_AFTER_MINUTES)) {
            return null;
        }

        if ($hung) {
            $this->nudge(sprintf(self::HUNG_EXECUTE_PROMPT, $hungExecute), $hungExecute);
        } else {
            $this->nudge(sprintf(self::PROMPT, $silent), (int) $silent);
        }

        return null;
    }

    /** When the run was told to carry on and has said nothing since, or null. */
    public static function unansweredNudgeAt(AgentTaskSession $session): ?int
    {
        $nudgedAt = (int) $session->get(self::NUDGED_AT);

        return $nudgedAt > (int) $session->last_message_at ? $nudgedAt : null;
    }

    private function nudge(string $prompt, int $stuckMinutes): void
    {
        $offset = (int) $this->session->turn_offset;

        // Past the turn being cut, and before the cut: a poll landing between the two must not read the
        // interrupted turn as the run failing.
        $this->session->turn_offset = $this->tick->closedTurns + 1;
        $this->session->saveOrFail();

        $harness = $this->harness ?? HarnessFactory::forSession($this->session);

        try {
            $harness->stop($this->session);
        } catch (Throwable $e) {
            report($e);

            // Nothing was cut, so no interrupted turn is coming: the next real one must still count.
            $this->session->turn_offset = $offset;
            $this->session->saveOrFail();

            return;
        }

        try {
            $harness->ask($this->session, $prompt);
        } catch (Throwable $e) {
            // The turn was cut, so the offset stays past it; the next silent tick nudges again.
            report($e);

            return;
        }

        $this->session->set(self::NUDGED_AT, Carbon::now()->getTimestampMs());

        $this->session->task?->emitLedgerEvent('coding.run.silence_recovered', payload: [
            'session_id' => $this->session->getId(),
            'silent_minutes' => $stuckMinutes,
        ]);
    }
}
