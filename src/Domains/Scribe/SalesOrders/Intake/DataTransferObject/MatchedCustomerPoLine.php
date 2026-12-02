<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrderLine as SalesOrderLineData;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoLineStatusEnum;

/**
 * A PO line checked against the catalog: which product it is, how many eaches, the client's price and the
 * stock at the default warehouse. Quantities are in eaches, the unit the ERP sells.
 */
final readonly class MatchedCustomerPoLine
{
    /**
     * @param list<string> $flags every problem found, a CustomerPoLineStatusEnum value or a detail
     * @param list<Variants> $candidates the products sharing the line's code, when it could not tell which one
     */
    public function __construct(
        public ParsedCustomerPoLine $line,
        public CustomerPoLineStatusEnum $status,
        public array $flags = [],
        public ?Variants $variant = null,
        public ?string $matchMethod = null,
        public int $unitsPerPack = 1,
        public ?float $eaches = null,
        public ?float $requestedEachPrice = null,
        public ?float $price = null,
        public ?string $priceSource = null,
        public ?int $warehouseId = null,
        public float $available = 0.0,
        public float $allocated = 0.0,
        public ?float $minimumOrderQuantity = null,
        public array $candidates = [],
    ) {
    }

    public function withFlag(string $flag): self
    {
        return new self(...[...get_object_vars($this), 'flags' => [...$this->flags, $flag]]);
    }

    /**
     * The same answer shown against another wording of the line: what the customer wrote, when the line was
     * matched from a person's change to it.
     */
    public function withLine(ParsedCustomerPoLine $line): self
    {
        return new self(...[...get_object_vars($this), 'line' => $line]);
    }

    public function isMatched(): bool
    {
        return $this->variant !== null && ! $this->status->isUnresolved();
    }

    /**
     * The PO line as a line of the sales order: eaches at the client's price when it matched. When it did not,
     * the customer's own price, in eaches when the PO states them and as written otherwise, so the order's
     * total is the PO's while the review holds the line open.
     */
    public function toSalesOrderLine(): SalesOrderLineData
    {
        $matched = $this->isMatched();

        $line = $this->line;

        return new SalesOrderLineData(
            description: (string) ($matched
                ? $this->variant->name
                : ($line->description ?? $line->customerCode ?? $line->upc ?? 'Unknown item')),
            quantity: (float) ($this->eaches ?? $line->quantity),
            unit_price: (float) ($matched ? $this->price : ($this->requestedEachPrice ?? $line->unitPrice ?? 0.0)),
            sku: $matched ? (string) $this->variant->sku : ($line->upc ?? $line->sku ?? $line->customerCode),
            inventory_variant_id: $matched ? $this->variant->getId() : null,
            match: $this->toMatch(),
        );
    }

    /**
     * What the sales order line keeps of the PO line, so the review shows what the customer asked for.
     *
     * @return array<string, mixed>
     */
    public function toMatch(): array
    {
        return [
            'position' => $this->line->position,
            'line' => $this->line->toArray(),
            'units_per_pack' => $this->unitsPerPack,
            'requested_each_price' => $this->requestedEachPrice,
            'price_source' => $this->priceSource,
            'match_method' => $this->matchMethod,
            'warehouses_id' => $this->warehouseId,
            'available_quantity' => $this->available,
            'allocated_quantity' => $this->allocated,
            'status' => $this->status->value,
            'flags' => $this->flags,
            ...($this->minimumOrderQuantity === null ? [] : ['minimum_order_quantity' => $this->minimumOrderQuantity]),
            ...($this->candidates === [] ? [] : ['candidates' => array_map(
                static fn (Variants $variant): array => [
                    'variant_id' => $variant->getId(),
                    'sku' => $variant->sku,
                    'name' => $variant->name,
                ],
                $this->candidates,
            )]),
        ];
    }
}
