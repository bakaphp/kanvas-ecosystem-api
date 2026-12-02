<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Bills\Actions\MarkBillPaidAction;
use Kanvas\Scribe\Bills\Enums\BillCollectionStateEnum;
use Kanvas\Scribe\Bills\Enums\BillDocumentStatusEnum;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Bills\Models\BillPaymentAllocation;
use Kanvas\Scribe\Invoices\Actions\Concerns\ReopensPaidInvoice;
use Kanvas\Scribe\Invoices\Enums\AllocationStatusEnum;
use Kanvas\Scribe\Invoices\Enums\ReversalReasonCodeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Ledger\Actions\ReverseJournalEntryAction;
use Kanvas\Scribe\Ledger\Services\JournalEntryLookupService;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;

/**
 * Takes a payment back off the books: a bounced cheque, a chargeback, money applied to the wrong document. Every
 * entry it posted gets its mirror, every document it settled gets its balance back, and the receipt issued for it
 * is voided. Nothing is deleted.
 *
 * Everything recorded under this payment's id goes with it: the write-off and withholding lines of the same
 * recording, and every invoice a customer credit left on it paid later. A settlement that has no payment behind
 * it (a credit note) is a decision of its own and stays.
 */
class ReversePaymentAction
{
    use LocksDocumentRow;
    use ReopensPaidInvoice;

    /** What the invoice and the bill composers post a payment's entries under, both keyed by the payment's id. */
    private const array JOURNAL_SOURCE_TYPES = ['payment', 'bill_payment'];

    /** `payments.reversal_reason` is 255 characters. */
    private const int MAX_REASON_LENGTH = 255;

    /** `bill_payment_allocations.reversal_reason` is 64 characters; the payment row keeps the reason whole. */
    private const int BILL_ALLOCATION_REASON_LENGTH = 64;

    public function __construct(
        public readonly Payment $payment,
        public readonly string $reason,
        public readonly ?UserInterface $user = null,
        public readonly ReversalReasonCodeEnum $reasonCode = ReversalReasonCodeEnum::OTHER,
        protected readonly JournalEntryLookupService $journalEntryLookup = new JournalEntryLookupService(),
        protected readonly CustomerCreditService $credits = new CustomerCreditService(),
    ) {
    }

    public function execute(): Payment
    {
        $reason = Str::trimToNull($this->reason)
            ?? throw new ValidationException('Say why the payment is being reversed.');

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new ValidationException(
                'The reason is too long: keep it under ' . self::MAX_REASON_LENGTH . ' characters.'
            );
        }

        // The payment row is what an allocation locks before it draws on the payment, so from here no new
        // document can be settled with it, and one arriving later finds it reversed.
        return $this->withRowLocked($this->payment, function () use ($reason): Payment {
            $payment = $this->payment;
            $this->assertReversible($payment);

            $invoiceAllocations = $this->activeAllocations(InvoicePaymentAllocation::class);
            $billAllocations = $this->activeAllocations(BillPaymentAllocation::class);

            $invoices = $this->lockDocuments(Invoice::class, $invoiceAllocations->pluck('invoice_id')->all());
            $bills = $this->lockDocuments(Bill::class, $billAllocations->pluck('bill_id')->all());

            $this->reverseJournalEntries($payment, $reason);
            $this->reverseAllocations($invoiceAllocations->concat($billAllocations), $reason);

            foreach ($invoices as $invoice) {
                $this->reopenAndRecompute($invoice, $this->user);
                $invoice->emitLedgerEvent('accounting.invoice.payment_reversed', payload: [
                    'invoice_number' => $invoice->invoice_number,
                    ...$this->eventPayload($payment, $reason),
                ]);
            }

            foreach ($bills as $bill) {
                $this->reopenBill($bill);
                $bill->emitLedgerEvent('accounting.bill.payment_reversed', payload: [
                    'bill_number' => $bill->bill_number,
                    ...$this->eventPayload($payment, $reason),
                ]);
            }

            $payment->status = PaymentStatusEnum::REVERSED;
            $payment->reversed_at = Carbon::now();
            $payment->reversed_by_users_id = $this->user?->getId();
            $payment->reversal_reason = $reason;
            $payment->saveOrFail();

            $this->voidReceipt($payment, $reason);
            $this->restoreRefundedCredit($payment);

            return $payment;
        });
    }

    private function assertReversible(Payment $payment): void
    {
        if ($payment->status === PaymentStatusEnum::REVERSED) {
            throw new ValidationException(
                "Payment {$payment->getId()} was already reversed"
                . ($payment->reversed_at !== null ? ' on ' . $payment->reversed_at->toDateString() : '') . '.'
            );
        }

        if ($payment->status === PaymentStatusEnum::FAILED) {
            throw new ValidationException(
                "Payment {$payment->getId()} failed, so it settled nothing and there is nothing to reverse."
            );
        }

        // A refund is its own outbound payment with its own entry. Reversing the money it was paid out of would
        // leave that refund standing against nothing.
        if ($this->credits->refundedNative($payment) > 0) {
            throw new ValidationException(
                "Part of payment {$payment->getId()} was refunded to the customer: reverse that refund first."
            );
        }
    }

    /**
     * A refund that is taken back gives the customer their credit again. The credit is looked up inside the
     * refund's own company: the id comes from a payment's metadata, which is not a place to trust across tenants.
     */
    private function restoreRefundedCredit(Payment $refund): void
    {
        $creditId = $refund->metadata[CustomerCreditService::REFUND_OF_KEY] ?? null;

        if ($creditId === null || $refund->direction !== PaymentDirectionEnum::OUTBOUND) {
            return;
        }

        /** @var Payment|null $credit */
        $credit = Payment::query()
            ->where('apps_id', $refund->apps_id)
            ->where('companies_id', $refund->companies_id)
            ->whereKey((int) $creditId)
            ->lockForUpdate()
            ->first();

        if ($credit !== null && $this->credits->isCredit($credit)) {
            $this->credits->restoreRefund($credit, (float) $refund->amount_native);
        }
    }

    /**
     * @template TAllocation of InvoicePaymentAllocation|BillPaymentAllocation
     *
     * @param class-string<TAllocation> $allocationClass
     *
     * @return Collection<int, TAllocation>
     */
    private function activeAllocations(string $allocationClass): Collection
    {
        return $allocationClass::query()
            ->where('payment_id', $this->payment->getId())
            ->where('status', AllocationStatusEnum::ACTIVE->value)
            ->orderBy('id')
            ->get();
    }

    /**
     * One row at a time by primary key, lowest id first: a locking read over the id list as a range would
     * gap-lock, and a fixed order is what keeps two reversals sharing a document from waiting on each other.
     *
     * @template TDocument of Invoice|Bill
     *
     * @param class-string<TDocument> $documentClass
     * @param list<int> $ids
     *
     * @return list<TDocument>
     */
    private function lockDocuments(string $documentClass, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return array_map(
            static fn (int $id): Model => $documentClass::query()->whereKey($id)->lockForUpdate()->firstOrFail(),
            $ids
        );
    }

    private function reverseJournalEntries(Payment $payment, string $reason): void
    {
        $entries = $this->journalEntryLookup->allPosted(
            appsId: (int) $payment->apps_id,
            companiesId: (int) $payment->companies_id,
            sourceTypes: self::JOURNAL_SOURCE_TYPES,
            sourceId: (int) $payment->getId(),
        );

        foreach ($entries as $entry) {
            new ReverseJournalEntryAction(
                original: $entry,
                app: $payment->app,
                company: $payment->company,
                memo: "Payment {$payment->getId()} reversed ({$reason}) — reverses JE {$entry->je_number}",
                user: $this->user,
            )->execute();
        }
    }

    /**
     * @param Collection<int, InvoicePaymentAllocation|BillPaymentAllocation> $allocations
     */
    private function reverseAllocations(Collection $allocations, string $reason): void
    {
        foreach ($allocations as $allocation) {
            $allocation->status = AllocationStatusEnum::REVERSED;
            $allocation->reversed_at = Carbon::now();
            $allocation->reversed_by_users_id = $this->user?->getId();
            $allocation->reversal_reason_code = $this->reasonCode->value;
            $allocation->reversal_reason = $allocation instanceof BillPaymentAllocation
                ? Str::limit($reason, self::BILL_ALLOCATION_REASON_LENGTH - 3)
                : $reason;
            $allocation->saveOrFail();
        }
    }

    /**
     * PAID is a terminal status the paid-recompute never leaves, so a bill this payment had settled is put back
     * to received first. One still covered by its other payments goes straight back to PAID.
     */
    private function reopenBill(Bill $bill): void
    {
        if ($bill->document_status === BillDocumentStatusEnum::PAID) {
            $bill->document_status = BillDocumentStatusEnum::RECEIVED;
            $bill->collection_state = BillCollectionStateEnum::CURRENT;
            $bill->paid_at = null;
            $bill->save();
        }

        new MarkBillPaidAction(bill: $bill, user: $this->user)->execute();
    }

    private function voidReceipt(Payment $payment, string $reason): void
    {
        $receipt = $payment->receipt()->first();

        if ($receipt === null || $receipt->isVoided()) {
            return;
        }

        $receipt->voided_at = Carbon::now();
        $receipt->voided_by_users_id = $this->user?->getId();
        $receipt->void_reason = $reason;
        $receipt->saveOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function eventPayload(Payment $payment, string $reason): array
    {
        return [
            'payment_id' => $payment->getId(),
            'amount_native' => $payment->amount_native,
            'currency' => $payment->currency,
            'reason' => $reason,
            'reason_code' => $this->reasonCode->value,
        ];
    }
}
