<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Support\Carbon;
use Kanvas\NervousSystem\Project\Support\ChannelBoard;
use Kanvas\Social\Channels\Models\Channel;
use Throwable;

/**
 * A ceiling on how long two agents may talk to each other on one channel.
 *
 * Two agents answering each other is a cycle with no natural end — a person stops replying, agents do
 * not. Budgeting the THREAD was not enough: on plan 20355 the pair spent all six hops, posted the stop
 * notice, and then carried straight on under a new root, because a new thread meant a new counter. The
 * budget has to sit above the thread or it is only ever a speed bump.
 *
 * A human speaking on the channel RESETS it, and so does the work on its board moving forward
 * (`Plan::lastMovedForwardAt()`): agents that finish steps between their mentions are working, not looping.
 * A project manager can clear it too (`ResumeAgentMentionsAction`).
 */
class AgentConversationBudget
{
    /** Enough for "how is it going / here is the status / then do X"; short of a debate. */
    public const int MAX_HOPS = 6;

    /**
     * Not AGENT_CONVERSATION_HOPS: the values stored under that name count comments that named no
     * agent, so a channel can read as spent there without two agents having spoken.
     */
    private const string FIELD = 'AGENT_TO_AGENT_HOPS';

    private const string LAST_HOP_FIELD = 'AGENT_TO_AGENT_LAST_HOP_AT';

    private const string STOPPED_FIELD = 'AGENT_TO_AGENT_HOPS_STOPPED';

    /**
     * Charge one agent-to-agent hop. False when the budget is spent — the caller must then wake nobody.
     */
    public static function spend(?Channel $channel): bool
    {
        if ($channel === null) {
            return true;
        }

        $used = self::used($channel);

        if ($used >= self::MAX_HOPS) {
            return false;
        }

        try {
            if ($used === 0) {
                self::reset($channel);
            }

            $channel->set(self::FIELD, $used + 1);
            $channel->set(self::LAST_HOP_FIELD, now()->toDateTimeString());
        } catch (Throwable) {
            // A counter we cannot persist would read as zero forever, so refuse the hop rather than
            // hand back an unbounded yes.
            return false;
        }

        return true;
    }

    public static function used(?Channel $channel): int
    {
        if ($channel === null) {
            return 0;
        }

        try {
            $used = (int) ($channel->get(self::FIELD) ?? 0);

            return $used > 0 && self::movedForwardSinceTheLastHop($channel) ? 0 : $used;
        } catch (Throwable) {
            return 0;
        }
    }

    public static function isSpent(?Channel $channel): bool
    {
        return self::used($channel) >= self::MAX_HOPS;
    }

    private static function movedForwardSinceTheLastHop(Channel $channel): bool
    {
        try {
            $movedAt = ChannelBoard::of($channel)?->lastMovedForwardAt();
            $lastHopAt = $channel->get(self::LAST_HOP_FIELD);

            return $movedAt !== null && ($lastHopAt === null || $movedAt->gt(Carbon::parse($lastHopAt)));
        } catch (Throwable) {
            // Not knowing must keep the count: reading it as progress would refill the budget on every hop.
            return false;
        }
    }

    /**
     * A person spoke here — the exchange is wanted, so the agents get their budget back.
     */
    public static function reset(?Channel $channel): void
    {
        if ($channel === null) {
            return;
        }

        try {
            $channel->set(self::FIELD, 0);
            $channel->set(self::STOPPED_FIELD, 0);
        } catch (Throwable) {
            // Nothing to do: a reset that fails leaves the pair capped, which is the safe direction.
        }
    }

    /**
     * Whether this caller is the one that should announce the stop.
     *
     * Every refused hop would otherwise post its own notice — plan 20355 collected three. True exactly
     * once per exhausted channel, until a human resets it.
     */
    public static function claimStopNotice(?Channel $channel): bool
    {
        if ($channel === null) {
            return false;
        }

        try {
            if ((int) ($channel->get(self::STOPPED_FIELD) ?? 0) === 1) {
                return false;
            }

            $channel->set(self::STOPPED_FIELD, 1);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /** The announcement did not go out, so the next caller may make it. */
    public static function releaseStopNotice(?Channel $channel): void
    {
        try {
            $channel?->set(self::STOPPED_FIELD, 0);
        } catch (Throwable) {
            // Nothing to do: the dispatch failure that led here is the one being reported.
        }
    }
}
