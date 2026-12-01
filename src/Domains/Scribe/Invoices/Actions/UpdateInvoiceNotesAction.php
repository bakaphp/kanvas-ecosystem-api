<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Actions;

use Kanvas\Scribe\Concerns\SetsDocumentNotes;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;

/**
 * Sets the notes of a draft invoice (SetsDocumentNotes) and nothing else: no line is rewritten and no tax line
 * is dropped, which sending the whole invoice through UpdateInvoiceAction would do.
 *
 * The draft has to be one whose content may still change (EditDraftInvoiceAction::assertEditable), read under
 * its row lock. An approval it is waiting on is left alone: a note changes no line, amount, customer or date,
 * which is what an approver signs off. An issued invoice's notes change through AmendInvoiceAction.
 */
class UpdateInvoiceNotesAction
{
    use LocksDocumentRow;
    use SetsDocumentNotes;

    /**
     * @param array{notes?: ?string, internal_notes?: ?string} $notes
     */
    public function __construct(
        protected readonly Invoice $invoice,
        protected readonly array $notes,
    ) {
    }

    public function execute(): Invoice
    {
        return $this->withRowLocked($this->invoice, function (): Invoice {
            EditDraftInvoiceAction::assertEditable($this->invoice);

            $this->setNotes($this->invoice, $this->notes);
            $this->invoice->saveOrFail();

            return $this->invoice;
        });
    }
}
