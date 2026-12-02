<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Actions;

use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Support\DataTransferObject\DocumentLineChange;
use Kanvas\Scribe\Support\Services\DocumentLineChangeService;
use Kanvas\Users\Models\Users;

/**
 * A person adds a line, changes a quantity, a price or a tax rate, or removes a line on an invoice that is
 * still a draft. Unlike a quote, a draft is rewritten in place: nobody outside holds it yet. Everything that
 * makes rewriting it safe is EditDraftInvoiceAction's (a fiscal number, an approval, a billing schedule's
 * total); the changes themselves land together or not at all (DocumentLineChangeService).
 */
class AdjustInvoiceLinesAction
{
    /**
     * @param list<DocumentLineChange> $changes
     */
    public function __construct(
        protected readonly Invoice $invoice,
        protected readonly Users $user,
        protected readonly array $changes,
        protected readonly ?string $reason = null,
    ) {
    }

    public function execute(): Invoice
    {
        $invoice = $this->invoice;

        // Before any line is worked out: an issued invoice is refused for what it is, not for the change asked.
        EditDraftInvoiceAction::assertEditable($invoice);

        $service = new DocumentLineChangeService(
            lineClass: InvoiceLineData::class,
            document: 'invoice',
            app: $invoice->app,
            company: $invoice->company,
            customer: $invoice->customer,
        );

        [$lines, $applied] = $service->apply($invoice->lines, $this->changes);

        if ($lines === []) {
            throw new ValidationException('An invoice needs at least one line: discard the draft instead.');
        }

        return new EditDraftInvoiceAction(
            invoice: $invoice,
            data: InvoiceData::forUpdate(
                invoice: $invoice,
                lines: $lines,
                metadata: DocumentLineChangeService::history(
                    $invoice->metadata,
                    $applied,
                    $this->user,
                    $this->reason
                ),
            ),
            user: $this->user,
            origin: ApprovalOriginEnum::UI,
        )->execute();
    }
}
