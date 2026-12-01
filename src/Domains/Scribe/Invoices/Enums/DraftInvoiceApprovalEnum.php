<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Enums;

/**
 * What became of the approval a draft was waiting on when it was edited.
 */
enum DraftInvoiceApprovalEnum: string
{
    case NONE_PENDING = 'none_pending';
    case REQUESTED_AGAIN = 'requested_again';
    case NOT_REQUESTED = 'not_requested';
}
