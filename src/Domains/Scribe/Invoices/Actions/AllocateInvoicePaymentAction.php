<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Actions;

use Baka\Support\Money;
use Baka\Users\Contracts\UserInterface;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Scribe\FxRates\Services\FxRateService;
use Kanvas\Scribe\Invoices\Enums\AllocationSourceTypeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Invoices\Services\InvoiceJournalEntryComposerService;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Ledger\Actions\PostJournalEntryAction;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Ledger\Services\AccountResolverService;
use Kanvas\Scribe\Payments\Actions\Concerns\GuardsPaymentAllocation;
use Kanvas\Scribe\Payments\Actions\CreateScribePaymentAction;
use Kanvas\Scribe\Payments\DataTransferObject\PaymentAdjustment;
use Kanvas\Scribe\Payments\Enums\ConfigurationEnum;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;
use Kanvas\Workflow\Enums\WorkflowEnum;
use RuntimeException;

/**
 * Records a payment against an ISSUED/SENT Invoice. Creates a Scribe.Payment if one isn't passed,
 * the allocation row, posts the Cash JE (DR Cash / CR AR) unless the invoice was imported from an
 * external system, and recomputes the invoice balance — flipping to PAID when fully covered.
 *
 * Pass `$payment` when the Payment row was created elsewhere (Mercury reconciliation, Stripe Billing
 * webhook, ADM Cloud sync). Omit it for ad-hoc operator entries; one will be synthesized using
 * the provided method + bank account.
 */
class AllocateInvoicePaymentAction
{
    use GuardsPaymentAllocation;
    use LocksDocumentRow;

    public function __construct(
        public readonly Invoice $invoice,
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
        public readonly ?Filesystem $proof = null,
        /** @var list<PaymentAdjustment> */
        public readonly array $adjustments = [],
        public readonly bool $keepExcessAsCredit = false,
        public readonly ?float $fxRateToBase = null,
        protected readonly InvoiceJournalEntryComposerService $composer = new InvoiceJournalEntryComposerService(),
        protected readonly AccountResolverService $accounts = new AccountResolverService(),
        protected readonly FxRateService $fxRates = new FxRateService(),
    ) {
    }

    public function execute(): InvoicePaymentAllocation
    {
        // Checked on the locked row: two payments on one invoice take turns, each against the balance the
        // other left.
        $allocation = $this->withRowLocked($this->invoice, function (): InvoicePaymentAllocation {
            $this->invoice->assertTakesPayments();

            if ($this->amountNative <= 0) {
                throw new RuntimeException("Payment allocation amount must be positive (got {$this->amountNative}).");
            }

            $invoice = $this->invoice;
            $fxRate = (float) $invoice->fx_rate_to_base;
            [$appliedNative, $excessNative] = $this->splitMoney($invoice, $fxRate);

            if ($this->payment !== null) {
                $this->assertPaymentCovers(
                    $this->payment,
                    $invoice,
                    Money::toBase($appliedNative, $fxRate),
                    PaymentDirectionEnum::INBOUND
                );
            }

            $metadata = CustomerCreditService::withoutReservedKeys($this->metadata);

            // A payment recorded elsewhere keeps the rate it came with; only money recorded here is valued
            // at the day it arrived.
            $cashFxRate = $this->payment === null ? $this->paymentDayRate($invoice, $fxRate) : $fxRate;

            $payment = $this->payment ?? new CreateScribePaymentAction(
                app: $invoice->app,
                company: $invoice->company,
                amountNative: $this->amountNative,
                currency: $invoice->currency,
                direction: PaymentDirectionEnum::INBOUND,
                method: $this->method,
                user: $this->user,
                fxRateToBase: $cashFxRate,
                paymentDate: $this->paidAt ?? Carbon::today(),
                bankAccountId: $this->bankAccountId,
                reference: $this->reference,
                notes: "Invoice {$invoice->invoice_number} payment",
                source: $this->source,
                metadata: $excessNative > 0
                    ? array_merge($metadata ?? [], [
                        CustomerCreditService::METADATA_KEY => CustomerCreditService::marker(
                            (int) $invoice->customer_organization_id,
                            AccountSubTypeEnum::CUSTOMER_OVERPAYMENTS
                        ),
                    ])
                    : $metadata,
            )->execute();

            $allocation = $this->recordAllocation(
                $payment,
                AllocationSourceTypeEnum::PAYMENT,
                $appliedNative,
                $metadata
            );

            $adjustments = array_map(
                fn (PaymentAdjustment $adjustment): InvoicePaymentAllocation => $this->recordAllocation(
                    $payment,
                    $adjustment->sourceType,
                    $adjustment->amountNative,
                    ['kind' => $adjustment->kind, 'account_sub_type' => $adjustment->account->value]
                ),
                $this->adjustments
            );

            // An imported invoice never booked its AR here (the external system is the books), so a
            // payment entry would credit an AR balance Kanvas never debited.
            if ($invoice->origin !== JournalEntryOriginEnum::EXTERNAL) {
                $jeData = $this->composer->composePayment(
                    invoice: $invoice,
                    allocation: $allocation,
                    cashAccountSubType: $this->cashAccountSubType,
                    adjustments: $adjustments,
                    excessNative: $excessNative,
                    cashFxRate: $cashFxRate,
                );
                new PostJournalEntryAction(
                    data: $jeData,
                    postedByUser: $this->user,
                )->execute();
            }

            new MarkInvoicePaidAction(
                invoice: $invoice,
                user: $this->user,
            )->execute();

            return $allocation->refresh();
        });

        if ($this->proof !== null) {
            $allocation->payment->addFile($this->proof, Payment::PROOF_FILE);
        }

        $allocation->payment?->fireWorkflowAfterCommit(
            WorkflowEnum::CREATED->value,
            [
                'app' => $allocation->payment->app,
                'entity' => 'payment',
            ]
        );

        return $allocation;
    }

    /**
     * How much of the money pays this invoice and how much is beyond it, once the non-cash lines have taken
     * their part of the balance.
     *
     * @return array{0: float, 1: float} applied, excess
     */
    private function splitMoney(Invoice $invoice, float $fxRate): array
    {
        $balance = Money::of($invoice->balance_due_native ?? 0);
        $adjusted = $this->adjustedTotal();

        if (Money::exceeds($adjusted, $balance)) {
            throw new ValidationException(
                'The write-off and withholdings (' . Money::format($adjusted) . ') exceed the remaining balance '
                . "{$invoice->balance_due_native} on invoice {$invoice->id}."
            );
        }

        $this->assertWriteOffWithinLimit($fxRate);

        $openForMoney = $balance->minus($adjusted);
        $excessNative = Money::exceeds($this->amountNative, $openForMoney)
            ? Money::stored(Money::of($this->amountNative)->minus($openForMoney))
            : 0.0;

        if ($excessNative > 0 && (! $this->keepExcessAsCredit || $this->payment !== null)) {
            throw new RuntimeException(
                "Payment amount {$this->amountNative} exceeds remaining balance "
                . "{$invoice->balance_due_native} on invoice {$invoice->id}. "
                . 'Keep the difference as the customer\'s credit, or lower the amount.'
            );
        }

        // An imported invoice posts no entry here, so a credit kept on it would have nothing booked behind it
        // and applying it later would take Customer Overpayments below zero.
        if ($excessNative > 0 && $invoice->origin === JournalEntryOriginEnum::EXTERNAL) {
            throw new ValidationException(
                "Invoice {$invoice->id} is kept in an external system: record the overpayment there, or lower the "
                . 'amount to the balance.'
            );
        }

        $appliedNative = $excessNative > 0 ? Money::stored($openForMoney) : $this->amountNative;

        if ($appliedNative <= 0) {
            throw new ValidationException(
                "Invoice {$invoice->id} has nothing left for this money to pay once the write-off and "
                . 'withholdings are applied.'
            );
        }

        return [$appliedNative, $excessNative];
    }

    private function adjustedTotal(): BigDecimal
    {
        $total = Money::of(0);

        foreach ($this->adjustments as $adjustment) {
            if ($adjustment->amountNative <= 0) {
                throw new ValidationException(
                    "A {$adjustment->sourceType->value} amount must be positive (got {$adjustment->amountNative})."
                );
            }

            $total = $total->plus(Money::of($adjustment->amountNative));
        }

        return $total;
    }

    private function assertWriteOffWithinLimit(float $fxRate): void
    {
        $writtenOff = Money::of(0);

        foreach ($this->adjustments as $adjustment) {
            if ($adjustment->sourceType === AllocationSourceTypeEnum::WRITE_OFF) {
                $writtenOff = $writtenOff->plus(Money::of(Money::toBase($adjustment->amountNative, $fxRate)));
            }
        }

        $limit = Money::of((float) (
            $this->invoice->company->get(ConfigurationEnum::WRITE_OFF_LIMIT->value)
            ?? ConfigurationEnum::DEFAULT_WRITE_OFF_LIMIT
        ));

        if ($writtenOff->isGreaterThan($limit)) {
            throw new ValidationException(
                'A payment may write off at most ' . Money::format($limit) . ' and this one writes off '
                . Money::format($writtenOff) . '. Use a credit note for a larger difference.'
            );
        }
    }

    /**
     * The rate of the day the money arrived, for an invoice in another currency than the ledger: the rate given,
     * else the published one. With neither, the invoice's own rate stands and no exchange difference is booked.
     */
    private function paymentDayRate(Invoice $invoice, float $invoiceRate): float
    {
        $ledgerCurrency = $this->accounts->ledgerCurrency($invoice->app, $invoice->company);

        if ($ledgerCurrency === null || strtoupper((string) $invoice->currency) === $ledgerCurrency) {
            return $invoiceRate;
        }

        return $this->fxRateToBase ?? $this->fxRates->conversionRate(
            $invoice->app,
            (string) $invoice->currency,
            $ledgerCurrency,
            $this->paidAt ?? Carbon::today()
        ) ?? $invoiceRate;
    }

    private function recordAllocation(
        Payment $payment,
        AllocationSourceTypeEnum $sourceType,
        float $amountNative,
        ?array $metadata
    ): InvoicePaymentAllocation {
        return InvoicePaymentAllocation::record(
            invoice: $this->invoice,
            payment: $payment,
            sourceType: $sourceType,
            amountNative: $amountNative,
            user: $this->user,
            allocatedAt: $this->paidAt,
            source: $this->source,
            metadata: $metadata,
        );
    }
}
