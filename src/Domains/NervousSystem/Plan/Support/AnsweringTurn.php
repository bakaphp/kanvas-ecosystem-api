<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Plan\Support;

use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Services\BlockOutcomeDeliveryService;
use Kanvas\Users\Models\Users;

/**
 * Who reads the reply of the turn running right now. An agent that changes a plan in a turn whose reply
 * already goes to the person who asked for it must not be woken to tell them the same thing again.
 *
 * Process-local and reset in a `finally`, like {@see ScopedToolPolicy}: queue workers outlive the turn.
 */
final class AnsweringTurn
{
    private static ?self $current = null;

    /** @var array<int, Plan> plans whose alerts wait for this turn's reply */
    private array $leftToTheReply = [];

    /**
     * @param Users|null $person the person at the keyboard, who reads the reply as it arrives
     * @param Plan|null $plan the plan whose asker the caller posts the reply to
     */
    public function __construct(
        private readonly Agent $agent,
        private readonly ?Users $person = null,
        private readonly ?Plan $plan = null,
    ) {
    }

    /**
     * @template T
     * @param callable(): T $turn
     * @return T
     */
    public function run(callable $turn): mixed
    {
        $previous = self::$current;
        self::$current = $this;

        try {
            return $turn();
        } finally {
            self::$current = $previous;
        }
    }

    public static function tellsTheAskerOf(Plan $plan, ?Agent $agent): bool
    {
        $turn = self::$current;

        if ($turn === null || $agent === null || ! $turn->agent->is($agent)) {
            return false;
        }

        $typedByTheAsker = $plan->origin_users_id !== null
            && $turn->person?->getId() === (int) $plan->origin_users_id;

        return $typedByTheAsker || (bool) $turn->plan?->is($plan);
    }

    /** The plan was closed or blocked in this turn, so its alerts wait to see whether the reply says so. */
    public static function leaveToTheReply(Plan $plan): void
    {
        if (self::$current !== null) {
            self::$current->leftToTheReply[$plan->getId()] = $plan;
        }
    }

    /**
     * Whether the person at the keyboard got a reply; without one the alerts speak after all. A reply a
     * caller posts is settled by that caller, which knows whether it was posted.
     */
    public function settle(bool $replied): void
    {
        if ($this->person === null) {
            return;
        }

        foreach ($this->leftToTheReply as $plan) {
            $delivery = new BlockOutcomeDeliveryService($plan);
            $cycle = $delivery->cycleBlockedByItsCreator();

            if (! $replied) {
                $plan->forgetAnswerIsComing();
            }

            if ($cycle === null) {
                continue;
            }

            $replied
                ? $delivery->claimDelivery($cycle, asCreator: true, deliver: static fn (): bool => true)
                : $delivery->releaseReservation($cycle);
        }

        $this->leftToTheReply = [];
    }
}
