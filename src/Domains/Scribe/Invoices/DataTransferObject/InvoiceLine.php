<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\DataTransferObject;

use Kanvas\Scribe\Invoices\Models\InvoiceLine as InvoiceLineModel;
use Kanvas\Scribe\Quotes\DataTransferObject\QuoteLine as QuoteLineData;
use Kanvas\Scribe\Quotes\Models\QuoteLine;
use Spatie\LaravelData\Data;

/**
 * Typed shape of one invoice line. Used by CreateInvoiceAction / UpdateInvoiceAction.
 */
class InvoiceLine extends Data
{
    public function __construct(
        public readonly string $description,
        public readonly float $quantity,
        public readonly float $unit_price_native,
        public readonly ?int $item_id = null,
        public readonly ?string $sku = null,
        public readonly ?int $sort_order = null,
        /** Overrides the account this line's JE debit/credit hits (e.g. a rebate's Control Acct#); null falls back to the document default. */
        public readonly ?int $account_id = null,
        public readonly ?float $discount_rate = null,
        public readonly float $discount_amount_native = 0.0,
        public readonly ?float $tax_rate = null,
        public readonly float $tax_amount_native = 0.0,
        public readonly ?array $tax_metadata = null,
        public readonly ?int $class_id = null,
        public readonly ?int $department_id = null,
        public readonly ?array $metadata = null,
    ) {
    }

    /**
     * A stored line as the data it was made from, to write it again when the draft is edited. Reached through
     * `::from($invoiceLine)`.
     */
    public static function fromInvoiceLine(InvoiceLineModel $line): self
    {
        return new self(
            description: (string) $line->description,
            quantity: (float) $line->quantity,
            unit_price_native: (float) $line->unit_price_native,
            item_id: $line->item_id,
            sku: $line->sku,
            sort_order: (int) $line->sort_order,
            account_id: $line->account_id,
            discount_rate: $line->discount_rate,
            discount_amount_native: (float) $line->discount_amount_native,
            tax_rate: $line->tax_rate,
            tax_amount_native: (float) $line->tax_amount_native,
            tax_metadata: $line->tax_metadata,
            class_id: $line->class_id,
            department_id: $line->department_id,
            metadata: $line->metadata,
        );
    }

    /**
     * A quote's line billed as it was quoted: same price, discount and tax. Reached through `::from($quoteLine)`.
     */
    public static function fromQuoteLine(QuoteLine $line): self
    {
        return new self(...QuoteLineData::from($line)->all());
    }

    public function lineSubtotalNative(): float
    {
        return $this->quantity * $this->unit_price_native;
    }

    public function lineTotalNative(): float
    {
        return $this->lineSubtotalNative() - $this->discount_amount_native + $this->tax_amount_native;
    }
}
