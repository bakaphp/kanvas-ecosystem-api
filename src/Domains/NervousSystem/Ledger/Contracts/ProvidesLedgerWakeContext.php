<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Contracts;

use Kanvas\NervousSystem\Ledger\Models\Event;

/**
 * A record an agent can be woken about. What it hands back is everything the agent is given to
 * decide on: plain data, as the record stands when the wake runs.
 */
interface ProvidesLedgerWakeContext
{
    /**
     * @return array<string, mixed>
     */
    public function ledgerWakeContext(Event $event): array;
}
