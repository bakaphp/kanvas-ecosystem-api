<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mercury\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Money;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\Mercury\DataTransferObject\MercuryInvoice;
use Kanvas\Connectors\Mercury\Enums\CustomFieldEnum;
use Kanvas\Connectors\Mercury\Enums\InvoiceStatusEnum;
use Kanvas\Connectors\Mercury\Services\MercuryInvoiceService;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\IssueInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * Two jobs, and keeping them apart is the point:
 *
 * 1. Invoices WE pushed — already booked. We record Mercury's status for visibility only, NO journal entry.
 *    "Paid" on Mercury means collected, not banked; the matcher settles it when the cash actually lands.
 * 2. Invoices created IN the Mercury UI — not on our books at all. We mirror and ISSUE them, posting
 *    DR AR / CR Revenue. Kanvas owns the GL here (unlike Acumatica, where the ERP does), so the entry is ours.
 */
class PullMercuryInvoicesAction
{
    private const string MERCURY_CURRENCY = 'USD';

    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly ?UserInterface $user = null,
        protected readonly ?MercuryInvoiceService $invoiceService = null,
    ) {
    }

    /**
     * @return array{synced: int, imported: int, skipped: int}
     */
    public function execute(): array
    {
        $service = $this->invoiceService ?? new MercuryInvoiceService($this->app, $this->company);

        $counts = ['synced' => 0, 'imported' => 0, 'skipped' => 0];

        // One invoice that cannot be placed must not stop the ones listed after it.
        foreach ($service->list() as $mercuryInvoice) {
            try {
                $counts[$this->pull($mercuryInvoice)]++;
            } catch (Throwable $e) {
                report($e);
                $counts['skipped']++;
            }
        }

        return $counts;
    }

    /**
     * @return 'synced'|'imported'|'skipped'
     */
    private function pull(MercuryInvoice $mercuryInvoice): string
    {
        $ours = $this->findLinkedInvoice($mercuryInvoice->id);

        if ($ours === null) {
            $sameNumber = $this->findBySameNumber($mercuryInvoice);

            if ($sameNumber !== null && ! $this->adopt($sameNumber, $mercuryInvoice)) {
                return 'skipped';
            }

            $ours = $sameNumber;
        }

        if ($ours !== null) {
            $this->syncStatus($ours, $mercuryInvoice);

            return 'synced';
        }

        return $this->importMercuryNative($mercuryInvoice) !== null ? 'imported' : 'skipped';
    }

    /**
     * Soft-deleted rows included: the number stays taken in the unique index after a delete.
     */
    private function findBySameNumber(MercuryInvoice $mercuryInvoice): ?Invoice
    {
        if (Str::trimToNull($mercuryInvoice->invoiceNumber) === null) {
            return null;
        }

        return Invoice::withTrashed()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->where('document_type', DocumentTypeEnum::INVOICE->value)
            ->where('invoice_number', $mercuryInvoice->invoiceNumber)
            ->first();
    }

    /**
     * Our invoice for the same customer, with the Mercury invoice's number, currency and total and no other
     * Mercury invoice, is that invoice (pushed before its link was kept, or typed into both): link it. Anything
     * else is left for a person: importing would book the receivable twice, and linking a stranger's invoice
     * would hand our customer someone else's pay link.
     */
    private function adopt(Invoice $invoice, MercuryInvoice $mercuryInvoice): bool
    {
        $customer = $this->resolveCustomer($mercuryInvoice);

        $sameInvoice = ! $invoice->is_deleted
            && $customer !== null
            && (int) $invoice->customer_organization_id === $customer->getId()
            && $invoice->currency === self::MERCURY_CURRENCY
            && Str::trimToNull((string) $invoice->get(CustomFieldEnum::INVOICE_ID->value)) === null
            && Money::minorUnits($invoice->total_native, self::MERCURY_CURRENCY)
                === Money::minorUnits($mercuryInvoice->amount, self::MERCURY_CURRENCY);

        if (! $sameInvoice) {
            return false;
        }

        $invoice->set(CustomFieldEnum::INVOICE_ID->value, $mercuryInvoice->id);

        return true;
    }

    /**
     * Deliberately does NOT mark the invoice PAID. Mercury "Paid" means collected, and the money may still be
     * in transit — crediting AR here books cash that hasn't arrived.
     */
    private function syncStatus(Invoice $invoice, MercuryInvoice $mercuryInvoice): void
    {
        $metadata = $invoice->metadata ?? [];
        $metadata['mercury_status'] = $mercuryInvoice->status->value;
        $metadata['mercury_status_synced_at'] = Carbon::now()->toIso8601String();

        $invoice->metadata = $metadata;
        $invoice->external_url = $mercuryInvoice->payPageUrl() ?? $invoice->external_url;
        $invoice->saveQuietly();
    }

    /**
     * Null when we can't safely place it: cancelled (no receivable), or an unidentifiable customer — booking
     * revenue against an unknown party is worse than skipping and saying so.
     */
    private function importMercuryNative(MercuryInvoice $mercuryInvoice): ?Invoice
    {
        if ($mercuryInvoice->status === InvoiceStatusEnum::CANCELLED) {
            return null;
        }

        $customer = $this->resolveCustomer($mercuryInvoice);

        if ($customer === null) {
            return null;
        }

        $draft = new CreateInvoiceAction(
            data: new InvoiceData(
                app: $this->app,
                company: $this->company,
                billable: $customer,
                lines: $this->lines($mercuryInvoice),
                currency: self::MERCURY_CURRENCY,
                fx_rate_to_base: 1.0,
                invoice_number: $mercuryInvoice->invoiceNumber,
                issued_date: $mercuryInvoice->invoiceDate ?? Carbon::now(),
                due_date: $mercuryInvoice->dueDate,
                source: 'mercury',
                external_id: $mercuryInvoice->id,
                external_url: $mercuryInvoice->payPageUrl(),
            ),
            user: $this->user,
        )->execute();

        $issued = new IssueInvoiceAction(
            invoice: $draft,
            billable: $customer,
            user: $this->user,
        )->execute();

        $issued->set(CustomFieldEnum::INVOICE_ID->value, $mercuryInvoice->id);

        return $issued;
    }

    /** Falls back to a single line for the total: the breakdown is nice, the AR figure is what must be right. */
    private function lines(MercuryInvoice $mercuryInvoice): DataCollection
    {
        $items = (array) ($mercuryInvoice->raw['lineItems'] ?? []);

        if ($items === []) {
            return new DataCollection(InvoiceLineData::class, [
                new InvoiceLineData(
                    description: 'Mercury invoice ' . ($mercuryInvoice->invoiceNumber ?? $mercuryInvoice->id),
                    quantity: 1,
                    unit_price_native: $mercuryInvoice->amount,
                ),
            ]);
        }

        return new DataCollection(InvoiceLineData::class, array_map(
            fn (array $item): InvoiceLineData => new InvoiceLineData(
                description: (string) ($item['name'] ?? 'Line item'),
                quantity: (float) ($item['quantity'] ?? 1),
                unit_price_native: (float) ($item['unitPrice'] ?? 0),
                tax_rate: isset($item['salesTaxRate']) ? (float) $item['salesTaxRate'] : null,
            ),
            $items,
        ));
    }

    /**
     * `external_id` finds the ones we imported; the custom field finds the ones we pushed.
     */
    private function findLinkedInvoice(string $mercuryInvoiceId): ?Invoice
    {
        return Invoice::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('external_id', $mercuryInvoiceId)
            ->first()
            ?? $this->findInvoiceByMercuryId($mercuryInvoiceId);
    }

    private function resolveCustomer(MercuryInvoice $mercuryInvoice): ?Organization
    {
        if ($mercuryInvoice->customerId === null) {
            return null;
        }

        /** @var Organization|null $organization */
        $organization = Organization::getByCustomFieldBuilderTransactionSafe(
            CustomFieldEnum::CUSTOMER_ID->value,
            $mercuryInvoice->customerId,
            $this->company,
        )
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->first();

        return $organization;
    }

    private function findInvoiceByMercuryId(string $mercuryInvoiceId): ?Invoice
    {
        /** @var Invoice|null $invoice */
        $invoice = Invoice::getByCustomFieldBuilderTransactionSafe(
            CustomFieldEnum::INVOICE_ID->value,
            $mercuryInvoiceId,
            $this->company,
        )
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->first();

        return $invoice;
    }
}
