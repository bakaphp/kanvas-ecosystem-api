<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Actions\Concerns;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Scribe\Invoices\Actions\MarkInvoicePaidAction;
use Kanvas\Scribe\Invoices\Enums\InvoiceCollectionStateEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;

trait ReopensPaidInvoice
{
    /**
     * Gives an invoice back the balance it had before a settlement was taken off it (a voided credit note, a
     * reversed payment). PAID is a terminal status the paid-recompute never leaves, so it is reopened here before
     * the recompute runs; an invoice the remaining allocations still cover goes straight back to PAID.
     */
    private function reopenAndRecompute(Invoice $invoice, ?UserInterface $user): Invoice
    {
        if ($invoice->document_status === InvoiceDocumentStatusEnum::PAID) {
            $invoice->document_status = $invoice->sent_at !== null
                ? InvoiceDocumentStatusEnum::SENT
                : InvoiceDocumentStatusEnum::ISSUED;
            $invoice->collection_state = InvoiceCollectionStateEnum::CURRENT;
            $invoice->paid_at = null;
            $invoice->save();
        }

        return new MarkInvoicePaidAction(invoice: $invoice, user: $user)->execute();
    }
}
