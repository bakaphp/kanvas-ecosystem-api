<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Enums;

/**
 * The company inboxes ScribePdfInboundWebhookJob receives on. One job, one pipeline (store the attachments,
 * classify, log, route), told apart by the receiver's gate: the accounting inbox takes every accounting
 * document, the customer PO inbox only customer POs, and never turns anything into a bill.
 */
enum ScribeInboxEnum: string
{
    case ACCOUNTING = 'accounting';
    case CUSTOMER_PO = 'orders';

    public function localPart(): string
    {
        return $this->value;
    }

    public function gate(): ReceiverConfigurationEnum
    {
        return match ($this) {
            self::ACCOUNTING => ReceiverConfigurationEnum::SCRIBE_PDF_INBOX,
            self::CUSTOMER_PO => ReceiverConfigurationEnum::SCRIBE_PO_INBOX,
        };
    }

    public function receiverName(): string
    {
        return match ($this) {
            self::ACCOUNTING => 'Accounting inbox',
            self::CUSTOMER_PO => 'Customer PO inbox',
        };
    }

    public function receiverDescription(): string
    {
        return match ($this) {
            self::ACCOUNTING => 'Supplier invoices and customer documents forwarded to the company accounting address',
            self::CUSTOMER_PO => 'Customer purchase orders (PDF, CSV, Excel or typed in the email) become sales '
                . 'orders to review',
        };
    }
}
