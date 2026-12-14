<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\BillableInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\FxRates\Services\FxRateService;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Models\Invoice as InvoiceModel;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Support\DocumentTotals;
use Kanvas\Scribe\Support\TaxRate;
use Kanvas\Souk\Orders\Models\Order;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * @property DataCollection<InvoiceLine> $lines
 * @property DataCollection<InvoiceTaxLine>|null $taxLines
 */
class Invoice extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly ?BillableInterface $billable,
        /** @var DataCollection<InvoiceLine> */
        public readonly DataCollection $lines,
        public readonly string $currency,
        public readonly float $fx_rate_to_base,
        public readonly DocumentTypeEnum $document_type = DocumentTypeEnum::INVOICE,
        public readonly ?string $invoice_number = null,
        public readonly ?int $net_terms_days = null,
        public readonly ?Carbon $issued_date = null,
        public readonly ?Carbon $due_date = null,
        public readonly ?Carbon $expected_payment_date = null,
        public readonly ?string $notes = null,
        public readonly ?string $internal_notes = null,
        public readonly ?string $terms = null,
        public readonly ?int $quote_id = null,
        public readonly ?Order $order = null,
        public readonly ?int $parent_invoice_id = null,
        public readonly ?array $regional_compliance = null,
        public readonly ?array $tax_metadata = null,
        public readonly ?array $metadata = null,
        public readonly string $tax_calculation_mode = 'exclusive',
        public readonly string $source = 'kanvas',
        public readonly ?string $external_id = null,
        public readonly ?string $external_url = null,
        public readonly JournalEntryOriginEnum $origin = JournalEntryOriginEnum::KANVAS,
        /** @var DataCollection<InvoiceTaxLine>|null */
        public readonly ?DataCollection $taxLines = null,
        public readonly ?string $billable_display_name = null,
        public readonly ?string $billable_legal_name = null,
        public readonly ?string $billable_tax_id = null,
        public readonly ?string $billable_email = null,
        public readonly ?array $billing_address_snapshot = null,
        public readonly ?array $shipping_address_snapshot = null,
    ) {
    }

    /**
     * @return array{0: array{subtotal: float, tax: float, discount: float, total: float}, 1: array{subtotal: float, tax: float, discount: float, total: float}}
     */
    public function totals(): array
    {
        return DocumentTotals::ofLines($this->lines->all(), $this->fx_rate_to_base);
    }

    /**
     * The invoice as it stands with its lines replaced: UpdateInvoiceAction rewrites the whole header and
     * the customer reference from this object, so everything not being changed has to be carried over or
     * it is blanked. Tax lines are not carried: they described the lines being replaced.
     *
     * @param list<InvoiceLine> $lines
     * @param array<string, mixed>|null $metadata the invoice's own when left out
     */
    public static function forUpdate(
        InvoiceModel $invoice,
        array $lines,
        ?string $notes = null,
        ?array $metadata = null
    ): self {
        return new self(
            app: $invoice->app,
            company: $invoice->company,
            billable: $invoice->customer,
            lines: new DataCollection(InvoiceLine::class, $lines),
            currency: $invoice->currency,
            fx_rate_to_base: (float) $invoice->fx_rate_to_base,
            document_type: $invoice->document_type,
            invoice_number: $invoice->invoice_number,
            net_terms_days: $invoice->net_terms_days,
            issued_date: $invoice->issued_date,
            due_date: $invoice->due_date,
            expected_payment_date: $invoice->expected_payment_date,
            notes: $notes ?? $invoice->notes,
            internal_notes: $invoice->internal_notes,
            terms: $invoice->terms,
            quote_id: $invoice->quote_id,
            parent_invoice_id: $invoice->parent_invoice_id,
            regional_compliance: $invoice->regional_compliance,
            tax_metadata: $invoice->tax_metadata,
            metadata: $metadata ?? $invoice->metadata,
            tax_calculation_mode: $invoice->tax_calculation_mode,
            billable_display_name: $invoice->billable_display_name,
            billable_legal_name: $invoice->billable_legal_name,
            billable_tax_id: $invoice->billable_tax_id,
            billable_email: $invoice->billable_email,
            billing_address_snapshot: $invoice->billing_address_snapshot,
            shipping_address_snapshot: $invoice->shipping_address_snapshot,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromMultiple(
        AppInterface $app,
        CompanyInterface $company,
        array $input,
    ): self {
        $billable = null;
        if (! empty($input['customer_organization_id'])) {
            /** @var Organization $billable */
            $billable = Organization::getByIdFromCompanyApp(
                (int) $input['customer_organization_id'],
                $company,
                $app,
            );
        }

        $lines = new DataCollection(InvoiceLine::class, array_map(
            fn (array $line): InvoiceLine => new InvoiceLine(
                description: $line['description'] ?? null,
                quantity: (float) ($line['quantity'] ?? 1),
                unit_price_native: (float) $line['unit_price_native'],
                discount_amount_native: (float) ($line['discount_amount_native'] ?? 0),
                discount_rate: isset($line['discount_rate']) ? (float) $line['discount_rate'] : null,
                tax_amount_native: TaxRate::ofInputLine($line),
                tax_rate: isset($line['tax_rate']) ? (float) $line['tax_rate'] : null,
                item_id: isset($line['item_id']) ? (int) $line['item_id'] : null,
                class_id: isset($line['class_id']) ? (int) $line['class_id'] : null,
                department_id: isset($line['department_id']) ? (int) $line['department_id'] : null,
                sort_order: isset($line['sort_order']) ? (int) $line['sort_order'] : null,
                metadata: $line['metadata'] ?? null,
            ),
            $input['lines'] ?? [],
        ));

        $currency = (string) $input['currency'];
        $issuedDate = isset($input['issued_date']) ? Carbon::parse((string) $input['issued_date']) : null;

        return new self(
            app: $app,
            company: $company,
            billable: $billable,
            lines: $lines,
            currency: $currency,
            fx_rate_to_base: isset($input['fx_rate_to_base'])
                ? (float) $input['fx_rate_to_base']
                : new FxRateService()->rateToLedger(
                    $app,
                    $company,
                    $currency,
                    $issuedDate ?? Carbon::today()
                ),
            document_type: isset($input['document_type'])
                ? DocumentTypeEnum::from((string) $input['document_type'])
                : DocumentTypeEnum::INVOICE,
            invoice_number: $input['invoice_number'] ?? null,
            net_terms_days: isset($input['net_terms_days']) ? (int) $input['net_terms_days'] : null,
            issued_date: $issuedDate,
            due_date: isset($input['due_date']) ? Carbon::parse((string) $input['due_date']) : null,
            expected_payment_date: isset($input['expected_payment_date'])
                ? Carbon::parse((string) $input['expected_payment_date'])
                : null,
            notes: $input['notes'] ?? null,
            internal_notes: $input['internal_notes'] ?? null,
            terms: $input['terms'] ?? null,
            quote_id: isset($input['quote_id']) ? (int) $input['quote_id'] : null,
            parent_invoice_id: isset($input['parent_invoice_id']) ? (int) $input['parent_invoice_id'] : null,
            regional_compliance: $input['regional_compliance'] ?? null,
            tax_metadata: $input['tax_metadata'] ?? null,
            metadata: $input['metadata'] ?? null,
            billable_display_name: $input['billable_display_name'] ?? null,
            billable_legal_name: $input['billable_legal_name'] ?? null,
            billable_tax_id: $input['billable_tax_id'] ?? null,
            billable_email: $input['billable_email'] ?? null,
            billing_address_snapshot: $input['billing_address_snapshot'] ?? null,
            shipping_address_snapshot: $input['shipping_address_snapshot'] ?? null,
        );
    }
}
