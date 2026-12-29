<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Enums;

enum MeetingDeliveryStatusEnum: string
{
    /** Queued or running: an agent's turn, the orchestrator's routing. */
    case PENDING = 'pending';

    case DELIVERED = 'delivered';

    /** The target already had this meeting: nothing was written and nobody was woken. */
    case DUPLICATE = 'duplicate';

    /** Nothing reached the target; asking again retries it. */
    case FAILED = 'failed';
}
