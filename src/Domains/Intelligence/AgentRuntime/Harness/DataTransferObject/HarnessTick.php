<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Spatie\LaravelData\Data;

/**
 * One poll of a session. The poller sees only this — never a runtime-specific payload.
 */
class HarnessTick extends Data
{
    /**
     * @param list<string>                     $narration      new agent text since the last tick
     * @param list<HarnessPermissionRequest>   $permissions    requests parked, waiting on a decision
     * @param list<HarnessQuestion>            $questions      forms the agent parked on, with their ids
     * @param list<string>                     $modelsObserved every model that produced a message this
     *                                                         tick; a value other than the pinned one
     *                                                         means the runtime substituted it
     * @param string|null                      $cursor         where to resume reading the conversation.
     *                                                         Opaque and owned by the runtime — store
     *                                                         it, never parse or compare it
     * @param int                              $closedTurns    turns the runtime has closed so far, for
     *                                                         `AgentTaskSession::$turn_offset` on resume
     * @param string|null                      $lastSaid       the agent's most recent text, for a
     *                                                         post-mortem when the run is stopped
     * @param string|null                      $activity       the current turn's latest step, said for a
     *                                                         person ("running `yarn tsc`"); null before
     *                                                         the agent has taken one
     * @param int|null                         $turnStartedAt  unix seconds the current turn's first message
     *                                                         was written
     * @param string|null                      $turnReply      the agent's last text in the CURRENT turn
     *                                                         only — what a coding chat posts back. Null
     *                                                         when the turn said nothing, rather than
     *                                                         repeating the previous turn's answer
     * @param string|null                      $runningTool    the tool call still running in the current
     *                                                         turn, by its tool's name
     * @param int|null                         $runningToolSince unix seconds that call started running
     */
    public function __construct(
        public readonly HarnessStatusEnum $status,
        public readonly HarnessUsage $usage,
        public readonly array $narration = [],
        public readonly array $permissions = [],
        public readonly array $questions = [],
        public readonly array $modelsObserved = [],
        public readonly ?string $cursor = null,
        public readonly ?int $lastMessageAt = null,
        public readonly ?string $error = null,
        public readonly int $closedTurns = 0,
        public readonly ?string $lastSaid = null,
        public readonly ?string $turnReply = null,
        public readonly ?string $activity = null,
        public readonly ?int $turnStartedAt = null,
        public readonly ?string $runningTool = null,
        public readonly ?int $runningToolSince = null,
    ) {
    }

    public function hasNarration(): bool
    {
        return $this->narration !== [];
    }

    /** How long `$tool` has been running as the current step, or null when it is not the running one. */
    public function minutesRunning(string $tool): ?int
    {
        if ($this->runningTool !== $tool || $this->runningToolSince === null) {
            return null;
        }

        return AgentTaskSession::minutesSince($this->runningToolSince * 1000);
    }

    /** The turn ended because Kanvas cut it short: a limit, a cancel, a pause. */
    public function wasInterrupted(): bool
    {
        return str_contains((string) $this->error, '"interrupted"');
    }

    /**
     * @param list<string> $expected
     */
    public function substitutedModel(array $expected): ?string
    {
        foreach ($this->modelsObserved as $model) {
            if (! in_array($model, $expected, true)) {
                return $model;
            }
        }

        return null;
    }
}
