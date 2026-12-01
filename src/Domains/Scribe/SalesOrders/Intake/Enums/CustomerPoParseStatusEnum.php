<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Enums;

enum CustomerPoParseStatusEnum: string
{
    case PARSED = 'parsed';

    /**
     * Nothing trustworthy could be read: a scanned PDF, an unsupported file, most quantities not numbers.
     */
    case UNREADABLE = 'unreadable';

    /**
     * A column map the model proposed failed the checks against the data; a person has to confirm it.
     */
    case LAYOUT_DOUBTFUL = 'layout_doubtful';
}
