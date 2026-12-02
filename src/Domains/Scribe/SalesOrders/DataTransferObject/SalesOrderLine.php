<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\DataTransferObject;

use Spatie\LaravelData\Data;

class SalesOrderLine extends Data
{
    public function __construct(
        public readonly string $description,
        public readonly float $quantity,
        public readonly float $unit_price,
        public readonly ?string $sku = null,
        public readonly ?int $inventory_variant_id = null,
        /** @var array<string, mixed>|null how the customer PO intake matched the line */
        public readonly ?array $match = null,
    ) {
    }

    /**
     * The line as a `sales_order_lines` row, without its number: the caller knows where it goes on the order.
     *
     * @return array<string, mixed>
     */
    public function rowValues(): array
    {
        return [
            'sku' => $this->sku,
            'inventory_variant_id' => $this->inventory_variant_id,
            'description' => mb_substr($this->description, 0, 500),
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'line_total' => $this->total(),
            'match' => $this->match,
        ];
    }

    public function total(): float
    {
        return round($this->quantity * $this->unit_price, 4);
    }
}
