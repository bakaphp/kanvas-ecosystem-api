<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Enums;

enum SignalDeliveryStatusEnum: string
{
    case DELIVERED = 'routed';
    case DUPLICATE = 'duplicate';

    case SAVED = 'saved';

    case FAILED = 'failed';

    public function reachedRecord(): bool
    {
        return in_array($this, [self::DELIVERED, self::SAVED, self::DUPLICATE], true);
    }
}
