<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Support;

use Closure;
use Illuminate\Support\Facades\Context;

/**
 * Marks everything an agent does after a ledger event woke it. Kept in Laravel's hidden context so
 * it also rides the jobs that run queues (a send, a notification), and the events those write are
 * known to come from a woken agent.
 */
final class LedgerWakeScope
{
    private const string KEY = 'ledger_wake_agent_id';

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function during(int $agentId, Closure $work): mixed
    {
        Context::addHidden(self::KEY, $agentId);

        try {
            return $work();
        } finally {
            Context::forgetHidden(self::KEY);
        }
    }

    public static function isActive(): bool
    {
        return Context::hasHidden(self::KEY);
    }
}
