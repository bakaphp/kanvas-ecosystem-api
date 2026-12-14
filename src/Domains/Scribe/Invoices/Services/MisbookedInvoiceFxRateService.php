<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Services;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\ElectronicInvoicing\Regimes\FiscalRegimes;
use Kanvas\Scribe\ElectronicInvoicing\Support\EcfCompliance;
use Kanvas\Scribe\ElectronicInvoicing\Support\EcfExchangeRate;
use Kanvas\Scribe\FxRates\Services\FxRateService;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceFxRepair;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Enums\AllocationStatusEnum;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoiceLine;
use Kanvas\Scribe\Ledger\Services\AccountResolverService;
use Kanvas\Scribe\Ledger\Services\JournalEntryLookupService;
use Kanvas\Scribe\Support\DocumentTotals;

/**
 * Finds the invoices booked at a rate of 1 in a ledger of another currency, the old default for an invoice created
 * with no rate, and works out the rate each should have been booked at: the one its e-CF declared to the authority,
 * else the one published for its issue date.
 *
 * Only an issued or sent invoice with nothing paid or credited on it is repaired here. A payment or credit applied
 * to one was booked at the same wrong rate, and revaluing it is left to a person.
 */
class MisbookedInvoiceFxRateService
{
    private const array OPEN_OR_PAID = [
        InvoiceDocumentStatusEnum::ISSUED->value,
        InvoiceDocumentStatusEnum::SENT->value,
        InvoiceDocumentStatusEnum::PAID->value,
    ];

    public function __construct(
        private readonly AccountResolverService $accounts = new AccountResolverService(),
        private readonly FxRateService $rates = new FxRateService(),
        private readonly JournalEntryLookupService $journal = new JournalEntryLookupService(),
    ) {
    }

    /**
     * @return list<InvoiceFxRepair>
     */
    public function plan(AppInterface $app, Companies $company): array
    {
        $ledger = $this->accounts->ledgerCurrency($app, $company);
        if ($ledger === null) {
            return [];
        }

        return Invoice::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->where('currency', '!=', $ledger)
            ->where('fx_rate_to_base', 1)
            ->whereIn('document_status', self::OPEN_OR_PAID)
            ->with('lines')
            ->orderBy('id')
            ->get()
            ->map(fn (Invoice $invoice): InvoiceFxRepair => $this->planFor($invoice, $ledger, $company))
            ->all();
    }

    /**
     * The invoice's totals from its lines, in its own currency and in the ledger currency at `$rate`, as
     * CreateInvoiceAction would have written them.
     *
     * @return array{0: array<string, float>, 1: array<string, float>} native and base: subtotal, tax, discount, total
     */
    public static function totals(Invoice $invoice, float $rate): array
    {
        return DocumentTotals::ofLines(
            $invoice->lines
                ->map(fn (InvoiceLine $line): InvoiceLineData => InvoiceLineData::fromInvoiceLine($line))
                ->all(),
            $rate
        );
    }

    public function whyNotRepairable(Invoice $invoice): ?string
    {
        if ($invoice->document_type !== DocumentTypeEnum::INVOICE) {
            return 'a credit or debit note: it is repaired with the invoice it modifies, by a person';
        }

        if ($invoice->document_status === InvoiceDocumentStatusEnum::PAID || (float) $invoice->paid_native > 0
            || $invoice->allocations()->where('status', '!=', AllocationStatusEnum::REVERSED->value)->exists()) {
            return 'payments or credits are applied to it, and they were booked at the same rate';
        }

        $original = $this->journal->findOriginalPosted(
            appsId: (int) $invoice->apps_id,
            companiesId: (int) $invoice->companies_id,
            sourceType: $invoice->document_type->journalSourceType(),
            sourceId: (int) $invoice->id,
        );

        return $original === null ? 'no posted journal entry to correct (imported, or never posted here)' : null;
    }

    private function planFor(Invoice $invoice, string $ledger, Companies $company): InvoiceFxRepair
    {
        [$rate, $source] = $this->rateFor($invoice, $ledger, $company);
        $skip = $rate === null
            ? 'no rate declared to the authority and none published for its issue date'
            : $this->whyNotRepairable($invoice);

        return new InvoiceFxRepair(
            invoice: $invoice,
            rate: $rate,
            rateSource: $source,
            totalBaseNow: (float) $invoice->total_base,
            totalBaseAfter: $rate !== null ? self::totals($invoice, $rate)[1]['total'] : null,
            skipReason: $skip,
        );
    }

    /**
     * The declared rate is in the regime's currency, so it is the ledger's rate only when the two are the same.
     *
     * @return array{0: ?float, 1: ?string}
     */
    private function rateFor(Invoice $invoice, string $ledger, Companies $company): array
    {
        $regime = FiscalRegimes::forCompany($company);
        $declared = EcfCompliance::draftSettings($invoice)[EcfExchangeRate::KEY] ?? null;

        if ($regime !== null && $regime->currency() === $ledger && is_numeric($declared) && (float) $declared > 0) {
            return [(float) $declared, 'declared to ' . $regime->authority()];
        }

        $issuedOn = Carbon::parse($invoice->issued_date ?? $invoice->created_at);

        try {
            return [
                $this->rates->rateToLedger(
                    $invoice->app,
                    $company,
                    (string) $invoice->currency,
                    $issuedOn
                ),
                'published for ' . $issuedOn->toDateString(),
            ];
        } catch (ValidationException) {
            return [null, null];
        }
    }
}
