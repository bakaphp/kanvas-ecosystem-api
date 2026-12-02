<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Enums;

/**
 * Why EditDraftInvoiceAction changed nothing, for a caller that words each case for its own reader.
 */
enum DraftInvoiceEditRefusalEnum: string
{
    case NOT_EDITABLE = 'not_editable';
    case SCHEDULED_TOTAL = 'scheduled_total';
    case APPROVAL_NOT_WITHDRAWN = 'approval_not_withdrawn';
    case UPDATE_FAILED = 'update_failed';
}
