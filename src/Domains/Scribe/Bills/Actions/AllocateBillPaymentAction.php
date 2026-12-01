<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Bills\Actions;

use Baka\Support\Money;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Scribe\Bills\Enums\BillDocumentStatusEnum;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Bills\Models\BillPaymentAllocation;
use Kanvas\Scribe\Bills\Services\BillJournalEntryComposerService;
use Kanvas\Scribe\Invoices\Enums\AllocationSourceTypeEnum;
use Kanvas\Scribe\Invoices\Enums\AllocationStatusEnum;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Ledger\Actions\PostJournalEntryAction;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\PaymentRuns\Actions\SyncPaymentRunsForBillAction;
use Kanvas\Scribe\Payments\Actions\Concerns\GuardsPaymentAllocation;
use Kanvas\Scribe\Payments\Actions\CreateScribePaymentAction;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentRecordedViaEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;
use Kanvas\Workflow\Enums\WorkflowEnum;
use RuntimeException;
use Throwable;

/**
 * Records an OUTBOUND payment against a RECEIVED Bill. Creates a Scribe.Payment if one isn't
 * passed, the allocation row, posts the Cash JE (DR AP / CR Cash), and recomputes the bill
 * balance — flipping to PAID when fully covered.
 *
 * Pass `$payment` when the Payment row was created elsewhere (Mercury reconciliation, ADM Cloud
 * sync). Omit it for ad-hoc operator entries or PDF auto-advance; one will be synthesized.
 */
class AllocateBillPaymentAction
{
    use GuardsPaymentAllocation;
    use LocksDocumentRow;

    public function __construct(
        public readonly Bill $bill,
        public readonly float $amountNative,
        public readonly PaymentMethodEnum $method = PaymentMethodEnum::MANUAL,
        public readonly AccountSubTypeEnum $cashAccountSubType = AccountSubTypeEnum::CASH_CHECKING,
        public readonly ?Payment $payment = null,
        public readonly ?int $bankAccountId = null,
        public readonly ?string $reference = null,
        public readonly ?UserInterface $user = null,
        public readonly string $source = 'kanvas',
        public readonly ?array $metadata = null,
        public readonly ?Carbon $paidAt = null,
        /**
         * Set false ONLY when the cash movement was already booked elsewhere — specifically, when a bank
         * feed parked this payment in Suspense before the bill existed. Posting DR AP / CR Cash again would
         * credit cash twice for one real-world payment. The caller then owes the books a DR AP / CR Suspense
         * entry to clear the payable; SettleBillFromSuspenseAction is the only thing that should do this.
         */
        public readonly bool $postCashJournalEntry = true,
        /**
         * Lands on the (apps_id, idempotency_key) unique index, so a second write of the same payment
         * fails at the database instead of paying the bill twice. RecordBillPaymentAction sets it.
         */
        public readonly ?string $idempotencyKey = null,
        /** Set on a payment reported from outside the bank (UI, agent, provider webhook): the bank still has to confirm it. */
        public readonly ?PaymentRecordedViaEnum $recordedVia = null,
        protected readonly BillJournalEntryComposerService $composer = new BillJournalEntryComposerService(),
    ) {
    }

    public function execute(): BillPaymentAllocation
    {
        // Checked on the locked row: two payments on one bill take turns, each against the balance the
        // other left.
        $allocation = $this->withRowLocked($this->bill, function (): BillPaymentAllocation {
            if ($this->bill->document_status !== BillDocumentStatusEnum::RECEIVED) {
                throw new RuntimeException(
                    "Bill {$this->bill->id} must be RECEIVED to allocate a payment "
                    . "(current status: {$this->bill->document_status->value}). Receive it first."
                );
            }

            if ($this->amountNative <= 0) {
                throw new RuntimeException("Payment allocation amount must be positive (got {$this->amountNative}).");
            }

            $balance = Money::of($this->bill->balance_due_native ?? 0);

            if (Money::of($this->amountNative)->isGreaterThan($balance->plus('0.0001'))) {
                throw new RuntimeException(
                    "Payment amount {$this->amountNative} exceeds remaining balance "
                    . "{$this->bill->balance_due_native} on bill {$this->bill->id}. "
                    . 'Overpayments are not supported in v1.'
                );
            }

            $bill = $this->bill;
            $fxRate = (float) $bill->fx_rate_to_base;

            if ($this->payment !== null) {
                $this->assertPaymentCovers(
                    $this->payment,
                    $bill,
                    Money::toBase($this->amountNative, $fxRate),
                    PaymentDirectionEnum::OUTBOUND
                );
            }

            $payment = $this->payment ?? new CreateScribePaymentAction(
                app: $bill->app,
                company: $bill->company,
                amountNative: $this->amountNative,
                currency: $bill->currency,
                direction: PaymentDirectionEnum::OUTBOUND,
                method: $this->method,
                user: $this->user,
                fxRateToBase: $fxRate,
                paymentDate: $this->paidAt ?? Carbon::today(),
                bankAccountId: $this->bankAccountId,
                reference: $this->reference,
                notes: "Bill {$bill->bill_number} payment",
                source: $this->source,
                metadata: CustomerCreditService::withoutReservedKeys($this->metadata),
            )->execute();

            if ($this->payment === null && $this->recordedVia !== null) {
                $payment->recorded_via = $this->recordedVia;
                $payment->saveOrFail();
            }

            $allocation = new BillPaymentAllocation();
            $allocation->apps_id = (int) $bill->apps_id;
            $allocation->companies_id = (int) $bill->companies_id;
            $allocation->bill_id = (int) $bill->id;
            $allocation->payment_id = (int) $payment->id;
            $allocation->source_type = AllocationSourceTypeEnum::PAYMENT->value;
            $allocation->status = AllocationStatusEnum::ACTIVE;
            $allocation->amount_native = $this->amountNative;
            $allocation->amount_base = Money::toBase($this->amountNative, $fxRate);
            $allocation->currency = $bill->currency;
            $allocation->fx_rate_to_base = $fxRate;
            $allocation->fx_rate_at = $bill->fx_rate_at ?? Carbon::now();
            $allocation->allocated_at = $this->paidAt ?? Carbon::now();
            $allocation->allocated_by_users_id = $this->user?->getId();
            $allocation->source = $this->source;
            $allocation->metadata = CustomerCreditService::withoutReservedKeys($this->metadata);
            $allocation->idempotency_key = $this->idempotencyKey;
            $allocation->save();

            if ($this->postCashJournalEntry) {
                $jeData = $this->composer->composePayment(
                    bill: $bill,
                    allocation: $allocation,
                    cashAccountSubType: $this->cashAccountSubType,
                );
                new PostJournalEntryAction(
                    data: $jeData,
                    postedByUser: $this->user,
                )->execute();
            }

            new MarkBillPaidAction(
                bill: $bill,
                user: $this->user,
            )->execute();

            return $allocation->refresh();
        });

        $allocation->payment?->fireWorkflowAfterCommit(
            WorkflowEnum::CREATED->value,
            [
                'app' => $allocation->payment->app,
                'entity' => 'payment',
            ]
        );

        // A payment run only mirrors the payment; failing to update it must never undo one.
        try {
            new SyncPaymentRunsForBillAction($this->bill->fresh() ?? $this->bill)->execute();
        } catch (Throwable $e) {
            report($e);
        }

        return $allocation;
    }
}
