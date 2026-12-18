<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\RecoverSilentHarnessRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * The command a run is in the middle of, kept from the last poll. A native build runs ten minutes as one
 * step and says nothing meanwhile, so "no new step" alone cannot tell a working run from a stuck one.
 */
final class RunningStep
{
    public const string FIELD = 'running_step';

    private function __construct(
        public readonly string $tool,
        public readonly int $since,
        public readonly string $activity,
    ) {
    }

    /** Written only when the running call changes: one long build is one write, not one per poll. */
    public static function record(AgentTaskSession $run, HarnessTick $tick): void
    {
        $stored = $run->get(self::FIELD);
        $now = $tick->runningTool !== null && $tick->runningToolSince !== null
            ? [
                'tool' => $tick->runningTool,
                'since' => $tick->runningToolSince,
                'activity' => Str::trimToNull($tick->activity) ?? $tick->runningTool,
            ]
            : null;

        if ($now === null && ! is_array($stored)) {
            return;
        }

        if ($now !== null && is_array($stored) && ($stored['since'] ?? null) === $now['since']
            && ($stored['tool'] ?? null) === $now['tool']
        ) {
            return;
        }

        $now === null ? $run->del(self::FIELD) : $run->set(self::FIELD, $now);
    }

    public static function of(AgentTaskSession $run): ?self
    {
        $stored = $run->get(self::FIELD);

        if (! is_array($stored) || ! is_string($stored['tool'] ?? null) || ! is_int($stored['since'] ?? null)) {
            return null;
        }

        return new self($stored['tool'], $stored['since'], (string) ($stored['activity'] ?? $stored['tool']));
    }

    public function minutes(): int
    {
        return AgentTaskSession::minutesSince($this->since * 1000);
    }

    /** An `execute` call never finishes on its own: past this long it is stuck, however busy it looks. */
    public function isHung(): bool
    {
        return $this->tool === RecoverSilentHarnessRunAction::EXECUTE_TOOL
            && $this->minutes() >= RecoverSilentHarnessRunAction::HUNG_EXECUTE_MINUTES;
    }
}
