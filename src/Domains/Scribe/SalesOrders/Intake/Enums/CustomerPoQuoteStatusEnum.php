<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Enums;

/**
 * Where the ERP quote of a confirmed customer PO stands.
 */
enum CustomerPoQuoteStatusEnum: string
{
    case PENDING = 'pending';
    case SENT = 'sent';
    case FAILED = 'failed';
}
