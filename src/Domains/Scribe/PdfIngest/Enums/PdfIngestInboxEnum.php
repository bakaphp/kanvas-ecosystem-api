<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Enums;

/**
 * The company inbox a document came in on. Scribe's own name for it: the receivers behind the two inboxes
 * belong to a connector, which this domain does not import.
 */
enum PdfIngestInboxEnum: string
{
    case ACCOUNTING = 'accounting';
    case CUSTOMER_PO = 'customer_po';

    public static function forCustomerPoInbox(bool $customerPoInbox): self
    {
        return $customerPoInbox ? self::CUSTOMER_PO : self::ACCOUNTING;
    }
}
