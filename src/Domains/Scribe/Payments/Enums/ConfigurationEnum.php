<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Enums;

enum ConfigurationEnum: string
{
    /** Company setting: the most one payment may write off, in the ledger currency. */
    case WRITE_OFF_LIMIT = 'scribe-payment-write-off-limit';

    public const float DEFAULT_WRITE_OFF_LIMIT = 1.0;
}
