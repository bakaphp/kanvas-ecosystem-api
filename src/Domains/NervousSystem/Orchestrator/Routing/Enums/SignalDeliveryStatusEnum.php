<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

enum SignalDeliveryStatusEnum: string
{
    case DELIVERED = 'routed';
    case DUPLICATE = 'duplicate';

    /** No agent to work it: nothing is written, the caller must hold the signal for review. */
    case NO_AGENT = 'skipped';

    case FAILED = 'failed';

    public function reachedRecord(): bool
    {
        return in_array($this, [self::DELIVERED, self::DUPLICATE], true);
    }
}
