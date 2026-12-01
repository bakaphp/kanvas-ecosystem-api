<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Actions;

use Baka\Support\Money;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Invoices\Actions\MarkInvoicePaidAction;
use Kanvas\Scribe\Invoices\Enums\AllocationSourceTypeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Invoices\Services\InvoiceJournalEntryComposerService;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Ledger\Actions\PostJournalEntryAction;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Payments\Actions\Concerns\GuardsPaymentAllocation;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;

/**
 * Pays an invoice with money the customer already has with the company (an earlier overpayment or a
 * prepayment). No cash moves: the liability goes down and so does the receivable.
 */
class ApplyCustomerCreditAction
{
    use GuardsPaymentAllocation;
    use LocksDocumentRow;

    public function __construct(
        public readonly Invoice $invoice,
        public readonly Payment $credit,
        public readonly float $amountNative,
        public readonly ?UserInterface $user = null,
        protected readonly InvoiceJournalEntryComposerService $composer = new InvoiceJournalEntryComposerService(),
        protected readonly CustomerCreditService $credits = new CustomerCreditService(),
    ) {
    }

    public function execute(): InvoicePaymentAllocation
    {
        return $this->withRowLocked($this->invoice, function (): InvoicePaymentAllocation {
            $invoice = $this->invoice;
            $invoice->assertTakesPayments();

            if ($this->amountNative <= 0) {
                throw new ValidationException("The amount to apply must be positive (got {$this->amountNative}).");
            }

            $balance = Money::of($invoice->balance_due_native ?? 0);

            if (Money::of($this->amountNative)->isGreaterThan($balance->plus('0.0001'))) {
                throw new ValidationException(
                    "The amount {$this->amountNative} exceeds the remaining balance {$invoice->balance_due_native} "
                    . "on invoice {$invoice->id}."
                );
            }

            // Said first in words a person can act on; the guard below repeats the amount check on the locked
            // payment row, so two applications of one credit take turns.
            $this->assertCreditPaysThisInvoice($invoice);
            $this->assertPaymentCovers(
                $this->credit,
                $invoice,
                Money::toBase($this->amountNative, (float) $invoice->fx_rate_to_base),
                PaymentDirectionEnum::INBOUND
            );

            $account = $this->credits->account($this->credit);

            $allocation = InvoicePaymentAllocation::record(
                invoice: $invoice,
                payment: $this->credit,
                sourceType: $account === AccountSubTypeEnum::CUSTOMER_PREPAYMENTS
                    ? AllocationSourceTypeEnum::PREPAYMENT
                    : AllocationSourceTypeEnum::OVERPAYMENT,
                amountNative: $this->amountNative,
                user: $this->user,
            );

            new PostJournalEntryAction(
                data: $this->composer->composeCreditApplication($invoice, $allocation, $account),
                postedByUser: $this->user,
            )->execute();

            new MarkInvoicePaidAction(invoice: $invoice, user: $this->user)->execute();

            return $allocation->refresh();
        });
    }

    private function assertCreditPaysThisInvoice(Invoice $invoice): void
    {
        // An imported invoice books nothing here, so the credit would go down with no entry lowering the
        // liability it was booked to.
        if ($invoice->origin === JournalEntryOriginEnum::EXTERNAL) {
            throw new ValidationException(
                "Invoice {$invoice->id} is kept in an external system: apply the customer's credit there."
            );
        }

        if ($this->credits->organizationId($this->credit) !== (int) $invoice->customer_organization_id) {
            throw new ValidationException(
                "Payment {$this->credit->getId()} is not a credit of the customer on invoice {$invoice->id}."
            );
        }

        if (strtoupper((string) $this->credit->currency) !== strtoupper((string) $invoice->currency)) {
            throw new ValidationException(
                "The credit is in {$this->credit->currency} and invoice {$invoice->id} is in {$invoice->currency}: "
                . 'a credit pays invoices of its own currency.'
            );
        }

        $available = $this->credits->availableNative($this->credit);

        if (Money::of($this->amountNative)->isGreaterThan(Money::of($available)->plus('0.0001'))) {
            throw new ValidationException(
                'The customer has ' . Money::format($available) . " {$this->credit->currency} left on payment "
                . "{$this->credit->getId()}: {$this->amountNative} does not fit."
            );
        }
    }
}
