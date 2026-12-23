<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\FinalizeHarnessSessionAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * Held by whatever reads a session's runtime and acts on it (the queued poller, a nudge, the foreground
 * smoke test), so one run is finalized, pushed and announced once.
 */
final class HarnessSessionLock
{
    /** Longer than any tick, the finalize push included: a lock that expires mid-tick lets a second one finalize. */
    private const int SECONDS = 900;

    public static function for(int $sessionId): Lock
    {
        return Cache::lock('harness-poll:' . $sessionId, self::SECONDS);
    }

    /**
     * For a caller outside the poller that watched the run end too. The poller, nudged by that end,
     * usually finalizes first, and a second finalize finds nothing left to push and reports the push as
     * failed: the run is finalized here only if nobody has.
     */
    public static function finalizeOnce(AgentTaskSession $session, HarnessTick $tick): AgentTaskSession
    {
        $lock = self::for($session->getId());
        $lock->block(60);

        try {
            if (! $session->refresh()->isLive()) {
                return $session;
            }

            // Here, not before the call: absorbing a terminal tick ends the row, which reads as finalized.
            new AbsorbHarnessTickAction($session, $tick, announce: false)->execute();

            return new FinalizeHarnessSessionAction($session, $tick)->execute();
        } finally {
            $lock->release();
        }
    }
}
