<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\FxRates\Services\FxRateService;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\Quotes\Models\QuoteLine;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;
use Spatie\LaravelData\DataCollection;

/**
 * A seller with no ERP has nobody else to invoice a confirmed sales order: its order gets one draft invoice
 * here, for the whole sales order, linked to the order. A seller with an ERP is invoiced there and the invoice
 * is imported, so this is never run for it.
 *
 * A draft only: a person issues it, and makes a payment link when they want one. An accepted quote is billed
 * line for line as it was quoted (its services, discounts and taxes included); a customer PO at the prices the
 * sales order was confirmed at. Asked again, it answers with the invoice the order already has.
 */
class CreateInvoiceForSalesOrderAction
{
    public function __construct(
        protected readonly SalesOrder $salesOrder,
    ) {
    }

    public function execute(): Invoice
    {
        $salesOrder = $this->salesOrder;
        $order = $salesOrder->order ?? throw new ValidationException(
            "Sales order {$salesOrder->order_number} has no order to invoice yet."
        );

        /** @var Invoice|null $already */
        $already = Invoice::query()
            ->fromApp((int) $salesOrder->apps_id)
            ->fromCompany((int) $salesOrder->companies_id)
            ->notDeleted()
            ->where('order_id', $order->getId())
            ->first();

        if ($already !== null) {
            return $already;
        }

        $quote = $salesOrder->po_source === PoSourceEnum::ACCEPTED_QUOTE ? $salesOrder->quote : null;

        return new CreateInvoiceAction(
            data: new InvoiceData(
                app: $salesOrder->app,
                company: $salesOrder->company,
                billable: $salesOrder->customer,
                lines: new DataCollection(InvoiceLineData::class, $this->lines($quote)),
                currency: $salesOrder->currency,
                fx_rate_to_base: new FxRateService()->rateToLedger(
                    $salesOrder->app,
                    $salesOrder->company,
                    (string) $salesOrder->currency,
                    Carbon::today()
                ),
                net_terms_days: $salesOrder->payment_terms_days,
                notes: $salesOrder->notes,
                terms: $quote?->terms,
                quote_id: $quote?->getId(),
                order: $order,
                regional_compliance: $quote?->regional_compliance,
                tax_calculation_mode: $quote?->tax_calculation_mode ?? 'exclusive',
            ),
            user: $salesOrder->user,
        )->execute();
    }

    /**
     * @return list<InvoiceLineData>
     */
    private function lines(?Quote $quote): array
    {
        if ($quote !== null) {
            return $quote->lines
                ->map(static fn (QuoteLine $line): InvoiceLineData => InvoiceLineData::from($line))
                ->all();
        }

        return $this->salesOrder->lines()->orderBy('line_number')->get()
            ->map(static fn (SalesOrderLine $line): InvoiceLineData => new InvoiceLineData(
                description: (string) $line->description,
                quantity: (float) $line->quantity,
                unit_price_native: (float) $line->unit_price,
                sku: $line->sku,
                sort_order: (int) $line->line_number,
            ))
            ->all();
    }
}
