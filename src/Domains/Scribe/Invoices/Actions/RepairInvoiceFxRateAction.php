<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Actions;

use Baka\Support\Money;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoiceLine;
use Kanvas\Scribe\Invoices\Models\InvoiceTaxLine;
use Kanvas\Scribe\Invoices\Services\InvoiceJournalEntryComposerService;
use Kanvas\Scribe\Invoices\Services\MisbookedInvoiceFxRateService;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Ledger\Actions\PostJournalEntryAction;
use Kanvas\Scribe\Ledger\Actions\ReverseJournalEntryAction;
use Kanvas\Scribe\Ledger\Services\JournalEntryLookupService;

/**
 * Books an issued invoice again at `$rate`: its lines, tax lines and totals in the ledger currency are rewritten as
 * CreateInvoiceAction would have written them, and its issue entry is reversed on the day it was posted and posted
 * again from the corrected invoice, so the books keep both and the month it was issued in carries the difference.
 * The amounts in the invoice's own currency never change.
 */
class RepairInvoiceFxRateAction
{
    use LocksDocumentRow;

    public function __construct(
        public readonly Invoice $invoice,
        public readonly float $rate,
        public readonly ?UserInterface $user = null,
        protected readonly MisbookedInvoiceFxRateService $planner = new MisbookedInvoiceFxRateService(),
        protected readonly InvoiceJournalEntryComposerService $composer = new InvoiceJournalEntryComposerService(),
        protected readonly JournalEntryLookupService $journal = new JournalEntryLookupService(),
    ) {
    }

    public function execute(): Invoice
    {
        if ($this->rate <= 0) {
            throw new ValidationException('The rate must be above 0.');
        }

        return $this->withRowLocked($this->invoice, function (): Invoice {
            $invoice = $this->invoice;
            $refusal = $this->planner->whyNotRepairable($invoice);
            if ($refusal !== null) {
                throw new ValidationException("Invoice {$invoice->getId()} is not repaired: {$refusal}.");
            }

            $original = $this->journal->findOriginalPosted(
                appsId: (int) $invoice->apps_id,
                companiesId: (int) $invoice->companies_id,
                sourceType: $invoice->document_type->journalSourceType(),
                sourceId: (int) $invoice->id,
            );
            $previousRate = (float) $invoice->fx_rate_to_base;
            $previousTotalBase = (float) $invoice->total_base;

            $this->rebase($invoice);

            new ReverseJournalEntryAction(
                original: $original,
                app: $invoice->app,
                company: $invoice->company,
                memo: "Invoice {$invoice->invoice_number} booked again at rate {$this->rate}, "
                    . "reverses JE {$original->je_number}",
                user: $this->user,
                postedAt: $original->posted_at,
                sourceType: $invoice->document_type->journalSourceType(),
                sourceId: $invoice->id,
            )->execute();

            new PostJournalEntryAction(
                data: $this->composer->composeIssue($invoice),
                postedByUser: $this->user,
            )->execute();

            $invoice->emitLedgerEvent(
                eventType: 'scribe.invoice.fx_rate_repaired',
                payload: [
                    'invoice_number' => $invoice->invoice_number,
                    'previous_rate' => $previousRate,
                    'rate' => $this->rate,
                    'previous_total_base' => $previousTotalBase,
                    'total_base' => (float) $invoice->total_base,
                    'reversed_je_id' => $original->id,
                ],
            );

            return $invoice;
        });
    }

    private function rebase(Invoice $invoice): void
    {
        $invoice->load(['lines', 'taxLines']);
        [$native, $base] = MisbookedInvoiceFxRateService::totals($invoice, $this->rate);
        $total = (float) $invoice->total_native;

        if (Money::exceeds($total, $native['total']) || Money::exceeds($native['total'], $total)) {
            throw new ValidationException(
                "Invoice {$invoice->getId()}'s lines do not add up to its total, so it is not rebooked."
            );
        }

        $invoice->lines->each(function (InvoiceLine $line): void {
            $line->unit_price_base = Money::toBase((float) $line->unit_price_native, $this->rate);
            $line->discount_amount_base = Money::toBase((float) $line->discount_amount_native, $this->rate);
            $line->tax_amount_base = Money::toBase((float) $line->tax_amount_native, $this->rate);
            $line->line_total_base = Money::toBase((float) $line->line_total_native, $this->rate);
            $line->save();
        });

        $invoice->taxLines->each(function (InvoiceTaxLine $taxLine): void {
            $taxLine->tax_amount_base = Money::toBase((float) $taxLine->tax_amount_native, $this->rate);
            $taxLine->save();
        });

        $invoice->fx_rate_to_base = $this->rate;
        $invoice->subtotal_base = $base['subtotal'];
        $invoice->tax_base = $base['tax'];
        $invoice->discount_base = $base['discount'];
        $invoice->total_base = $base['total'];
        $invoice->paid_base = 0.0;
        $invoice->balance_due_base = $base['total'];
        $invoice->save();
    }
}
