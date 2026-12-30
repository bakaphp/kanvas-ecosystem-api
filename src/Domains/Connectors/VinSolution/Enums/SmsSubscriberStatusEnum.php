<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Enums;

/**
 * What VinSolutions holds for texts to one number. A number nobody asked about is `Pending`,
 * which is not a stop request, so only an explicit opt-out counts as one.
 */
enum SmsSubscriberStatusEnum: string
{
    case OPTED_IN = 'OptIn';
    case OPTED_OUT = 'OptOut';
}
