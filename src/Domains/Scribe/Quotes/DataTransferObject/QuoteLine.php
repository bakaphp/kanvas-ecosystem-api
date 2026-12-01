<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Quotes\DataTransferObject;

use Kanvas\Scribe\Quotes\Models\QuoteLine as QuoteLineModel;
use Spatie\LaravelData\Data;

class QuoteLine extends Data
{
    public function __construct(
        public readonly string $description,
        public readonly float $quantity,
        public readonly float $unit_price_native,
        public readonly ?int $item_id = null,
        public readonly ?string $sku = null,
        public readonly ?int $sort_order = null,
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
     * A stored line as the data it was made from, to write it again on a revision. Reached through
     * `::from($quoteLine)`.
     */
    public static function fromQuoteLine(QuoteLineModel $line): self
    {
        return new self(
            description: (string) $line->description,
            quantity: (float) $line->quantity,
            unit_price_native: (float) $line->unit_price_native,
            item_id: $line->item_id,
            sku: $line->sku,
            sort_order: (int) $line->sort_order,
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

    public function lineSubtotalNative(): float
    {
        return $this->quantity * $this->unit_price_native;
    }

    public function lineTotalNative(): float
    {
        return $this->lineSubtotalNative() - $this->discount_amount_native + $this->tax_amount_native;
    }
}
