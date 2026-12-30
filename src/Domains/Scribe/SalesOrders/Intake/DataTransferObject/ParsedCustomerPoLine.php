<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Baka\Support\Money;

/**
 * One line exactly as the customer wrote it. Nothing here is matched or priced yet.
 */
final readonly class ParsedCustomerPoLine
{
    private const string TOTAL_TOLERANCE = '0.02';

    /**
     * @param array<string, mixed> $raw the row as read, kept for the review
     */
    public function __construct(
        public int $position,
        public array $raw,
        public ?string $upc = null,
        public ?string $sku = null,
        public ?string $customerCode = null,
        public ?string $description = null,
        public ?float $quantity = null,
        public ?string $quantityUnit = null,
        public ?float $unitPrice = null,
        public ?float $lineTotal = null,
        public bool $readable = true,
        public ?string $poNumber = null,
    ) {
    }

    public function atPosition(int $position): self
    {
        return self::fromArray([...$this->toArray(), 'position' => $position]);
    }

    public function onPo(string $poNumber): self
    {
        return self::fromArray([...$this->toArray(), 'po_number' => $poNumber]);
    }

    public function alsoDescribedAs(string $more): self
    {
        return self::fromArray([...$this->toArray(), 'description' => trim("{$this->description} {$more}")]);
    }

    /**
     * How many units the unit label says the whole line is: "2 boxes - 6 items" is 6, "1 box - 3 items" is 3.
     */
    public function unitsStatedInLabel(): ?int
    {
        $unit = (string) $this->quantityUnit;

        return preg_match('/(\d+)\s*(items?|units?|pcs?|pieces?|ea)\b/i', $unit, $match) === 1
            ? (int) $match[1]
            : null;
    }

    /**
     * Whether that many units at the line's unit price give its total, to the cent on each side: it tells a
     * price per item from a price per pack, and a rightly mapped quantity column from a wrong one.
     */
    public function totalIsFor(float $units): bool
    {
        if ($this->unitPrice === null || $this->lineTotal === null) {
            return false;
        }

        return Money::of($units)
            ->multipliedBy(Money::of($this->unitPrice))
            ->minus(Money::of($this->lineTotal))
            ->abs()
            ->isLessThanOrEqualTo(self::TOTAL_TOLERANCE);
    }

    /**
     * @param array<string, mixed> $line as toArray() wrote it
     */
    public static function fromArray(array $line): self
    {
        $number = fn (string $key): ?float => is_numeric($line[$key] ?? null) ? (float) $line[$key] : null;

        return new self(
            position: (int) ($line['position'] ?? 0),
            raw: (array) ($line['raw'] ?? []),
            upc: $line['upc'] ?? null,
            sku: $line['sku'] ?? null,
            customerCode: $line['customer_code'] ?? null,
            description: $line['description'] ?? null,
            quantity: $number('quantity'),
            quantityUnit: $line['quantity_unit'] ?? null,
            unitPrice: $number('unit_price'),
            lineTotal: $number('line_total'),
            readable: (bool) ($line['readable'] ?? true),
            poNumber: $line['po_number'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'position' => $this->position,
            'raw' => $this->raw,
            'upc' => $this->upc,
            'sku' => $this->sku,
            'customer_code' => $this->customerCode,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'quantity_unit' => $this->quantityUnit,
            'unit_price' => $this->unitPrice,
            'line_total' => $this->lineTotal,
            'readable' => $this->readable,
            'po_number' => $this->poNumber,
        ];
    }
}
