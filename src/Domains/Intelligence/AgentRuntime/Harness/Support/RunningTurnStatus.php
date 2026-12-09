<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * One place that renders a running turn in words, so the minute-by-minute progress line and the reply a
 * person gets when they write mid-turn never word the same turn differently.
 *
 * `turnStartedAt` is unix seconds; `lastMessageAt` is milliseconds (the harness divides one and not the
 * other). Convert each where it is read, never mix them.
 */
final class RunningTurnStatus
{
    /** Two of a chat's one-minute polls, so one late tick does not leave the person without a status. */
    private const int REMEMBER_SECONDS = 150;

    /**
     * The per-minute "still working" line. Its note is the tick's new narration, so a minute with nothing
     * new said repeats no note.
     */
    public static function progressLine(int $minute, HarnessTick $tick): string
    {
        $line = '⏳ Still working · ' . $minute . ' min'
            . ($tick->activity !== null ? ' · ' . $tick->activity : '');

        $note = trim((string) Arr::last($tick->narration));

        if ($note !== '') {
            $line .= "\n\n> " . Str::limit(str_replace("\n", ' ', $note), 300);
        }

        return $line;
    }

    /**
     * Kept by the poller on every tick, so the reply to a mid-turn message costs no read of the runtime:
     * a poll reads the whole conversation from its first message, which is seconds on a long job and
     * would run inside the person's own request. Forgotten when the turn is not running, so a new turn
     * never answers with the last one's step.
     */
    public static function remember(AgentTaskSession $session, HarnessTick $tick): void
    {
        if ($tick->status !== HarnessStatusEnum::RUNNING) {
            Cache::forget(self::key($session));

            return;
        }

        Cache::put(self::key($session), self::forSteer($session, $tick), self::REMEMBER_SECONDS);
    }

    public static function recall(AgentTaskSession $session): ?string
    {
        $status = Cache::get(self::key($session));

        return is_string($status) ? $status : null;
    }

    /**
     * What a person sees the instant they write while a turn is running: their message is queued, and the
     * line says what the agent is on, how long since it last said anything (so they know the wait), and
     * how to stop it.
     */
    public static function forSteer(AgentTaskSession $session, HarnessTick $tick): string
    {
        $now = Carbon::now()->getTimestamp();

        $step = $tick->activity ?? 'working';
        $quietFor = $tick->lastMessageAt !== null
            ? self::minutes($now - intdiv($tick->lastMessageAt, 1000))
            : null;
        $turnFor = $tick->turnStartedAt !== null
            ? self::minutes($now - $tick->turnStartedAt)
            : null;

        $where = '📨 It will read this after the step it is on.'
            . "\nNow: " . $step
            . ($quietFor !== null ? ' · ' . $quietFor . ' into this step' : '')
            . ($turnFor !== null ? ' · ' . $turnFor . ' into the turn' : '');

        $note = trim((string) ($tick->lastSaid ?? ''));

        if ($note !== '') {
            $where .= "\nLast note: " . Str::limit(str_replace("\n", ' ', $note), 200);
        }

        $stop = $session->isAttended() ? '`stop`' : '`/stop`';

        return $where . "\nSend " . $stop . ' to stop it now.';
    }

    private static function key(AgentTaskSession $session): string
    {
        return 'harness:turn-status:' . $session->getId();
    }

    private static function minutes(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return $seconds < 60
            ? $seconds . ' sec'
            : intdiv($seconds, 60) . ' min';
    }
}
