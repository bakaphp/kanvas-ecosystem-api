<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Kanvas\NervousSystem\Ledger\Models\Event;

/**
 * Raised in-process for every row the ledger saves. Backend logic listens to this one:
 * `LedgerEventBroadcast` is for clients, can be switched off per app and swallows its failures.
 */
final class LedgerEventAppended
{
    use Dispatchable;

    public function __construct(
        public readonly Event $event,
    ) {
    }
}
