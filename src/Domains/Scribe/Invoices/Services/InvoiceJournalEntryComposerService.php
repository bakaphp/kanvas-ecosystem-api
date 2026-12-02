<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Services;

use Baka\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Scribe\ElectronicInvoicing\Regimes\FiscalRegimes;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Ledger\DataTransferObject\JournalEntry as JournalEntryData;
use Kanvas\Scribe\Ledger\DataTransferObject\JournalEntryLine as JournalEntryLineData;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\Ledger\Services\AccountResolverService;
use Kanvas\Scribe\Ledger\Services\JournalEntryRoundingService;
use Spatie\LaravelData\DataCollection;

/**
 * Composes the JE shape for every state transition on an Invoice.
 *
 * The Invoice carries apps_id + companies_id; this composer uses the inherited `app()` and `company()`
 * BelongsTo relations (from KanvasModelTrait) to derive scope — callers never pass App + Company explicitly.
 *
 * Shapes (per plan §3.5):
 *
 *   IssueInvoice (DR AR / CR Revenue + CR Sales Tax Payable)
 *     DR Accounts Receivable     {total}
 *       CR Service Revenue         {subtotal - discount}
 *       CR Sales Tax Payable       {tax}        (one line per tax jurisdiction when invoice_tax_lines populated;
 *                                                 single fallback line when not)
 *
 *   ApplyPayment (DR Cash / CR AR) — composed per allocation when MarkInvoicePaidAction fires
 *     DR Cash — Checking          {amount}
 *       CR Accounts Receivable     {amount}
 *
 *   Void — a mirror reversal of the issue JE, posted by VoidInvoiceAction through ReverseJournalEntryAction.
 *
 * @see plan §3.5 sub-ledger → GL auto-posting table
 */
class InvoiceJournalEntryComposerService
{
    public function __construct(
        protected readonly AccountResolverService $accountResolver = new AccountResolverService(),
    ) {
    }

    public function composeIssue(Invoice $invoice): JournalEntryData
    {
        return $this->composeReceivable($invoice);
    }

    /**
     * A debit note books like the invoice it adds to — more AR, more revenue, more tax payable — under
     * its own source type, so voiding or reversing it finds its own JE and never the parent's.
     */
    public function composeDebitNote(Invoice $debitNote): JournalEntryData
    {
        return $this->composeReceivable($debitNote);
    }

    private function composeReceivable(Invoice $invoice): JournalEntryData
    {
        $label = $invoice->document_type->label();
        $app = $invoice->app;
        $company = $invoice->company;
        $billableType = 'organization'; // Phase 4: Org-only
        $billableId = $invoice->customer_organization_id;

        $arAccount = $this->accountResolver->bySubType($app, $company, AccountSubTypeEnum::ACCOUNTS_RECEIVABLE);
        $revenueAccount = $this->accountResolver->bySubType($app, $company, AccountSubTypeEnum::SERVICE_REVENUE);

        $netRevenueNative = Money::stored(Money::of((float) $invoice->subtotal_native)->minus(Money::of((float) $invoice->discount_native)));
        $netRevenueBase = Money::stored(Money::of((float) $invoice->subtotal_base)->minus(Money::of((float) $invoice->discount_base)));
        $totalNative = (float) $invoice->total_native;
        $totalBase = (float) $invoice->total_base;
        $currency = $invoice->currency;
        $fxRate = (float) $invoice->fx_rate_to_base;

        $lines = [
            // DR Accounts Receivable
            new JournalEntryLineData(
                account_id: $arAccount->id,
                debit_native: $totalNative,
                credit_native: 0.0,
                debit_base: $totalBase,
                credit_base: 0.0,
                currency: $currency,
                fx_rate_to_base: $fxRate,
                sort_order: 0,
                customer_billable_type: $billableType,
                customer_billable_id: $billableId,
                memo: "{$label} {$invoice->invoice_number} — AR",
            ),
            // CR Revenue (net of discount)
            new JournalEntryLineData(
                account_id: $revenueAccount->id,
                debit_native: 0.0,
                credit_native: $netRevenueNative,
                debit_base: 0.0,
                credit_base: $netRevenueBase,
                currency: $currency,
                fx_rate_to_base: $fxRate,
                sort_order: 1,
                customer_billable_type: $billableType,
                customer_billable_id: $billableId,
                memo: "{$label} {$invoice->invoice_number} — Revenue",
            ),
        ];

        array_push($lines, ...$this->buildTaxLines(
            $invoice,
            credit: true,
            memoSuffix: '',
            startSortOrder: 2
        ));

        return new JournalEntryData(
            app: $app,
            company: $company,
            postedAt: $invoice->issued_date ?? Carbon::now(),
            sourceType: $invoice->document_type->journalSourceType(),
            lines: new DataCollection(JournalEntryLineData::class, JournalEntryRoundingService::absorbInto($lines, 1)),
            sourceId: $invoice->id,
            memo: "{$label} {$invoice->invoice_number} issued",
            source: $invoice->source,
            externalId: $invoice->external_id,
            origin: $invoice->origin,
        );
    }

    /**
     * One entry for everything a payment settles on an invoice:
     *
     *   DR Cash                      {money received, at the payment day's rate}
     *   DR write-off / tax withheld  {each non-cash line, at the invoice's rate}
     *   DR/CR Realized FX            {what the money is worth today against what AR carried}
     *     CR Accounts Receivable     {everything settled, at the invoice's rate}
     *     CR Customer Overpayments   {money received beyond the balance}
     *
     * AR clears at the rate it was booked at, so the exchange difference lands on the realized FX accounts and
     * never stays inside receivables.
     *
     * @param list<InvoicePaymentAllocation> $adjustments the non-cash allocations recorded with this payment
     * @param float $excessNative money received beyond the invoice, kept as the customer's credit
     * @param float|null $cashFxRate the payment day's rate; null books the money at the invoice's rate
     */
    public function composePayment(
        Invoice $invoice,
        InvoicePaymentAllocation $allocation,
        AccountSubTypeEnum $cashAccountSubType = AccountSubTypeEnum::CASH_CHECKING,
        array $adjustments = [],
        float $excessNative = 0.0,
        ?float $cashFxRate = null,
    ): JournalEntryData {
        $app = $invoice->app;
        $company = $invoice->company;

        $arAccount = $this->accountResolver->bySubType($app, $company, AccountSubTypeEnum::ACCOUNTS_RECEIVABLE);
        // The bank the payment names is where the money moved; the sub-type is only the fallback.
        $cashAccount = $allocation->payment?->bankAccount?->glAccount
            ?? $this->accountResolver->bySubType($app, $company, $cashAccountSubType);

        $currency = $allocation->currency;
        $fxRate = (float) $allocation->fx_rate_to_base;
        $cashFxRate ??= $fxRate;

        $cashNative = Money::stored(Money::of((float) $allocation->amount_native)->plus(Money::of($excessNative)));
        // At one rate the parts are added, never re-converted as a whole: two roundings would leave a cent of
        // "exchange difference" on a payment that has none.
        $cashBase = $cashFxRate === $fxRate
            ? Money::stored(
                Money::of((float) $allocation->amount_base)->plus(Money::of(Money::toBase($excessNative, $cashFxRate)))
            )
            : Money::toBase($cashNative, $cashFxRate);
        $settledNative = Money::of((float) $allocation->amount_native);
        $settledBase = Money::of((float) $allocation->amount_base);

        $lines = [
            new JournalEntryLineData(
                account_id: $cashAccount->id,
                debit_native: $cashNative,
                credit_native: 0.0,
                debit_base: $cashBase,
                credit_base: 0.0,
                currency: $currency,
                fx_rate_to_base: $cashFxRate,
                sort_order: 0,
                memo: "Invoice {$invoice->invoice_number} — Payment received",
            ),
        ];

        foreach ($adjustments as $adjustment) {
            $settledNative = $settledNative->plus(Money::of((float) $adjustment->amount_native));
            $settledBase = $settledBase->plus(Money::of((float) $adjustment->amount_base));

            $lines[] = new JournalEntryLineData(
                account_id: $this->accountResolver->bySubType(
                    $app,
                    $company,
                    AccountSubTypeEnum::from((string) $adjustment->metadata['account_sub_type'])
                )->id,
                debit_native: (float) $adjustment->amount_native,
                credit_native: 0.0,
                debit_base: (float) $adjustment->amount_base,
                credit_base: 0.0,
                currency: $currency,
                fx_rate_to_base: $fxRate,
                sort_order: count($lines),
                memo: "Invoice {$invoice->invoice_number} — "
                    . str_replace('_', ' ', (string) $adjustment->metadata['kind']),
            );
        }

        $lines[] = new JournalEntryLineData(
            account_id: $arAccount->id,
            debit_native: 0.0,
            credit_native: Money::stored($settledNative),
            debit_base: 0.0,
            credit_base: Money::stored($settledBase),
            currency: $currency,
            fx_rate_to_base: $fxRate,
            sort_order: count($lines),
            customer_billable_type: 'organization',
            customer_billable_id: $invoice->customer_organization_id,
            memo: "Invoice {$invoice->invoice_number} — AR cleared",
        );

        $excessBase = Money::of(0);

        if ($excessNative > 0) {
            $excessBase = Money::of(Money::toBase($excessNative, $cashFxRate));

            $lines[] = new JournalEntryLineData(
                account_id: $this->accountResolver->bySubType(
                    $app,
                    $company,
                    AccountSubTypeEnum::CUSTOMER_OVERPAYMENTS
                )->id,
                debit_native: 0.0,
                credit_native: $excessNative,
                debit_base: 0.0,
                credit_base: Money::stored($excessBase),
                currency: $currency,
                fx_rate_to_base: $cashFxRate,
                sort_order: count($lines),
                customer_billable_type: 'organization',
                customer_billable_id: $invoice->customer_organization_id,
                memo: "Invoice {$invoice->invoice_number} — Overpayment kept as customer credit",
            );
        }

        // Cash at today's rate against AR at the invoice's: only the money line can differ, the non-cash lines
        // and AR share one rate.
        $fxDifference = Money::of($cashBase)
            ->minus(Money::of((float) $allocation->amount_base))
            ->minus($excessBase);

        if (! $fxDifference->isZero()) {
            $gain = $fxDifference->isPositive();
            $amount = Money::stored($fxDifference->abs());

            $lines[] = new JournalEntryLineData(
                account_id: $this->accountResolver->bySubType(
                    $app,
                    $company,
                    $gain ? AccountSubTypeEnum::REALIZED_FX_GAIN : AccountSubTypeEnum::REALIZED_FX_LOSS
                )->id,
                // The difference only exists in the ledger's currency: the customer paid the invoice in full.
                debit_native: $gain ? 0.0 : $amount,
                credit_native: $gain ? $amount : 0.0,
                debit_base: $gain ? 0.0 : $amount,
                credit_base: $gain ? $amount : 0.0,
                currency: $this->accountResolver->ledgerCurrency($app, $company) ?? $currency,
                fx_rate_to_base: 1.0,
                sort_order: count($lines),
                memo: "Invoice {$invoice->invoice_number} — Exchange difference",
            );
        }

        return new JournalEntryData(
            app: $app,
            company: $company,
            postedAt: $allocation->allocated_at,
            sourceType: 'payment',
            lines: new DataCollection(JournalEntryLineData::class, $lines),
            sourceId: $allocation->payment_id,
            memo: "Invoice {$invoice->invoice_number} payment",
            source: $allocation->source,
            externalId: $allocation->external_id,
            origin: JournalEntryOriginEnum::KANVAS,
        );
    }

    /**
     * Applying money the customer already had with us (an earlier overpayment or a prepayment): the liability
     * goes down and so does the receivable. No cash line, the money was banked when it arrived.
     */
    public function composeCreditApplication(
        Invoice $invoice,
        InvoicePaymentAllocation $allocation,
        AccountSubTypeEnum $creditAccount,
    ): JournalEntryData {
        $app = $invoice->app;
        $company = $invoice->company;
        $amountNative = (float) $allocation->amount_native;
        $amountBase = (float) $allocation->amount_base;
        $fxRate = (float) $allocation->fx_rate_to_base;

        $lines = [
            new JournalEntryLineData(
                account_id: $this->accountResolver->bySubType($app, $company, $creditAccount)->id,
                debit_native: $amountNative,
                credit_native: 0.0,
                debit_base: $amountBase,
                credit_base: 0.0,
                currency: $allocation->currency,
                fx_rate_to_base: $fxRate,
                sort_order: 0,
                customer_billable_type: 'organization',
                customer_billable_id: $invoice->customer_organization_id,
                memo: "Invoice {$invoice->invoice_number} — Customer credit applied",
            ),
            new JournalEntryLineData(
                account_id: $this->accountResolver->bySubType(
                    $app,
                    $company,
                    AccountSubTypeEnum::ACCOUNTS_RECEIVABLE
                )->id,
                debit_native: 0.0,
                credit_native: $amountNative,
                debit_base: 0.0,
                credit_base: $amountBase,
                currency: $allocation->currency,
                fx_rate_to_base: $fxRate,
                sort_order: 1,
                customer_billable_type: 'organization',
                customer_billable_id: $invoice->customer_organization_id,
                memo: "Invoice {$invoice->invoice_number} — AR cleared",
            ),
        ];

        return new JournalEntryData(
            app: $app,
            company: $company,
            postedAt: $allocation->allocated_at,
            sourceType: 'payment',
            lines: new DataCollection(JournalEntryLineData::class, $lines),
            sourceId: $allocation->payment_id,
            memo: "Invoice {$invoice->invoice_number} customer credit applied",
            source: $allocation->source,
            externalId: $allocation->external_id,
            origin: JournalEntryOriginEnum::KANVAS,
        );
    }

    /**
     * Credit-note JE — inverse of the issue JE. Reduces revenue, reduces tax-payable, reduces AR.
     *
     *   DR Service Revenue        {net of discount}      (reverses earlier revenue recognition)
     *   DR Sales Tax Payable      {tax}                   (reverses the tax liability)
     *     CR Accounts Receivable   {total}                (reduces customer balance)
     *
     * When a line carries its own account_id (e.g. a back-end-rebate's Control Acct#), that line debits
     * its own account instead of Service Revenue — one JE line per distinct account, lines sharing an
     * account are summed together. Falls back to the single Service-Revenue line when no line overrides it.
     *
     * The credit_note Invoice row carries POSITIVE amounts; the JE direction is what makes it a credit.
     */
    public function composeCreditNote(Invoice $creditNote): JournalEntryData
    {
        $app = $creditNote->app;
        $company = $creditNote->company;
        $billableType = 'organization'; // Phase 4: Org-only
        $billableId = $creditNote->customer_organization_id;

        $arAccount = $this->accountResolver->bySubType($app, $company, AccountSubTypeEnum::ACCOUNTS_RECEIVABLE);

        $totalNative = (float) $creditNote->total_native;
        $totalBase = (float) $creditNote->total_base;
        $currency = $creditNote->currency;
        $fxRate = (float) $creditNote->fx_rate_to_base;

        $codedLines = $creditNote->lines->whereNotNull('account_id');

        if ($codedLines->isNotEmpty()) {
            $lines = $this->composeCreditNoteDebitLinesByAccount(
                $creditNote,
                $codedLines,
                $billableType,
                $billableId,
                $currency,
                $fxRate,
            );
        } else {
            $revenueAccount = $this->accountResolver->bySubType($app, $company, AccountSubTypeEnum::SERVICE_REVENUE);
            $netRevenueNative = Money::stored(Money::of((float) $creditNote->subtotal_native)->minus(Money::of((float) $creditNote->discount_native)));
            $netRevenueBase = Money::stored(Money::of((float) $creditNote->subtotal_base)->minus(Money::of((float) $creditNote->discount_base)));

            $lines = [
                // DR Revenue
                new JournalEntryLineData(
                    account_id: $revenueAccount->id,
                    debit_native: $netRevenueNative,
                    credit_native: 0.0,
                    debit_base: $netRevenueBase,
                    credit_base: 0.0,
                    currency: $currency,
                    fx_rate_to_base: $fxRate,
                    sort_order: 0,
                    customer_billable_type: $billableType,
                    customer_billable_id: $billableId,
                    memo: "Credit Note {$creditNote->invoice_number} — Revenue reversal",
                ),
            ];
        }

        array_push($lines, ...$this->buildTaxLines(
            $creditNote,
            credit: false,
            memoSuffix: ' reversal',
            startSortOrder: 1
        ));

        // CR Accounts Receivable
        $lines[] = new JournalEntryLineData(
            account_id: $arAccount->id,
            debit_native: 0.0,
            credit_native: $totalNative,
            debit_base: 0.0,
            credit_base: $totalBase,
            currency: $currency,
            fx_rate_to_base: $fxRate,
            sort_order: count($lines),
            customer_billable_type: $billableType,
            customer_billable_id: $billableId,
            memo: "Credit Note {$creditNote->invoice_number} — AR reduction",
        );

        return new JournalEntryData(
            app: $app,
            company: $company,
            postedAt: $creditNote->issued_date ?? Carbon::now(),
            sourceType: 'credit_note',
            lines: new DataCollection(JournalEntryLineData::class, JournalEntryRoundingService::absorbInto($lines, 0)),
            sourceId: $creditNote->id,
            memo: "Credit Note {$creditNote->invoice_number} issued",
            source: $creditNote->source,
            externalId: $creditNote->external_id,
            origin: $creditNote->origin,
        );
    }

    /**
     * One DR JE line per distinct account_id among the coded lines (lines sharing an account are summed).
     *
     * @return array<int, JournalEntryLineData>
     */
    private function composeCreditNoteDebitLinesByAccount(
        Invoice $creditNote,
        Collection $codedLines,
        string $billableType,
        ?int $billableId,
        string $currency,
        float $fxRate,
    ): array {
        $lines = [];
        $sortOrder = 0;

        foreach ($codedLines->groupBy('account_id') as $accountId => $groupLines) {
            $account = Account::getById($accountId, $creditNote->app);

            $lines[] = new JournalEntryLineData(
                account_id: $account->id,
                debit_native: (float) $groupLines->sum('line_total_native'),
                credit_native: 0.0,
                debit_base: (float) $groupLines->sum('line_total_base'),
                credit_base: 0.0,
                currency: $currency,
                fx_rate_to_base: $fxRate,
                sort_order: $sortOrder++,
                customer_billable_type: $billableType,
                customer_billable_id: $billableId,
                memo: "Credit Note {$creditNote->invoice_number} — {$account->name}",
            );
        }

        return $lines;
    }

    /**
     * Shared by composeIssue (credit: true) and composeCreditNote (credit: false, " reversal" suffix):
     * one tax-payable line per jurisdiction when tax_lines are populated, else a single fallback line
     * off the header tax_native/tax_base. Empty array when there's no tax to book.
     *
     * @return array<int, JournalEntryLineData>
     */
    private function buildTaxLines(
        Invoice $invoice,
        bool $credit,
        string $memoSuffix,
        int $startSortOrder
    ): array {
        $taxNative = (float) $invoice->tax_native;

        if ($taxNative <= 0) {
            return [];
        }

        $label = $invoice->document_type->label();
        $currency = $invoice->currency;
        $fxRate = (float) $invoice->fx_rate_to_base;
        $taxLines = $invoice->taxLines;

        if ($taxLines->isEmpty()) {
            $taxAccount = $this->accountResolver->bySubType($invoice->app, $invoice->company, AccountSubTypeEnum::SALES_TAX_PAYABLE);

            return [
                new JournalEntryLineData(
                    account_id: $taxAccount->id,
                    debit_native: $credit ? 0.0 : $taxNative,
                    credit_native: $credit ? $taxNative : 0.0,
                    debit_base: $credit ? 0.0 : (float) $invoice->tax_base,
                    credit_base: $credit ? (float) $invoice->tax_base : 0.0,
                    currency: $currency,
                    fx_rate_to_base: $fxRate,
                    sort_order: $startSortOrder,
                    memo: "{$label} {$invoice->invoice_number} — Sales Tax{$memoSuffix}",
                ),
            ];
        }

        $lines = [];
        $sortOrder = $startSortOrder;
        foreach ($taxLines as $taxLine) {
            $taxAccount = $this->resolveTaxAccount($invoice, $taxLine->jurisdiction);
            $lines[] = new JournalEntryLineData(
                account_id: $taxAccount->id,
                debit_native: $credit ? 0.0 : (float) $taxLine->tax_amount_native,
                credit_native: $credit ? (float) $taxLine->tax_amount_native : 0.0,
                debit_base: $credit ? 0.0 : (float) $taxLine->tax_amount_base,
                credit_base: $credit ? (float) $taxLine->tax_amount_base : 0.0,
                currency: $currency,
                fx_rate_to_base: $fxRate,
                sort_order: $sortOrder++,
                memo: "{$label} {$invoice->invoice_number} — {$taxLine->name}{$memoSuffix}",
            );
        }

        return $lines;
    }

    /**
     * A tax line posts to its jurisdiction's own payable account (DR: ITBIS) when the regime names one and the
     * company's chart has it; anything else to the generic sales tax payable.
     */
    private function resolveTaxAccount(Invoice $invoice, ?string $jurisdiction): Account
    {
        $app = $invoice->app;
        $company = $invoice->company;
        $subType = FiscalRegimes::find($jurisdiction)?->salesTaxAccountSubType();

        if ($subType !== null) {
            $account = $this->accountResolver->bySubTypeOrNull($app, $company, $subType);
            if ($account !== null) {
                return $account;
            }
        }

        return $this->accountResolver->bySubType($app, $company, AccountSubTypeEnum::SALES_TAX_PAYABLE);
    }
}
