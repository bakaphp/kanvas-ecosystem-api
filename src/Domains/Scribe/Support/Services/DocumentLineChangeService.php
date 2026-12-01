<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Support\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Money;
use Baka\Support\Str;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Inventory\Variants\Services\VariantPriceService;
use Kanvas\Scribe\Concerns\ChecksLineChanges;
use Kanvas\Scribe\Support\DataTransferObject\DocumentLineChange;
use Kanvas\Scribe\Support\Enums\LineOperationEnum;
use Kanvas\Scribe\Support\TaxRate;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

/**
 * Applies a person's add / update / remove to the lines of a quote or a draft invoice, the two documents
 * whose lines are priced by a person. Their line data are the same shape, so one set of rules serves both;
 * what each does with the result differs (a quote is revised, a draft invoice is rewritten) and stays in its
 * own action. A customer PO's lines follow other rules (the price list decides, never a person) and are
 * changed by AdjustCustomerPoLinesAction.
 *
 * The changes are checked as they are applied: the first that cannot be made stops them all, and the caller
 * has written nothing yet.
 */
class DocumentLineChangeService
{
    use ChecksLineChanges;

    public const string CHANGES_KEY = 'line_changes';

    /**
     * @param class-string<Data> $lineClass the document's line data: QuoteLine or InvoiceLine
     * @param string $document what the person calls it, for the messages: "quote", "invoice"
     */
    public function __construct(
        private readonly string $lineClass,
        private readonly string $document,
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
        private readonly ?Organization $customer,
    ) {
    }

    /**
     * @param iterable<Model> $stored the document's lines as they are stored
     * @param list<DocumentLineChange> $changes
     *
     * @return array{0: list<Data>, 1: list<array<string, mixed>>} the lines afterwards, and what was changed
     */
    public function apply(iterable $stored, array $changes): array
    {
        $this->assertSomeChanges($changes);

        $lines = [];
        foreach ($stored as $line) {
            $lines[$line->getKey()] = ($this->lineClass)::from($line);
        }

        $applied = [];

        foreach ($changes as $change) {
            $applied[] = match ($change->operation) {
                LineOperationEnum::ADD => $this->add($lines, $change),
                LineOperationEnum::UPDATE => $this->update($lines, $change),
                LineOperationEnum::REMOVE => $this->remove($lines, $change),
            };
        }

        return [array_values($lines), $applied];
    }

    /**
     * The document's metadata with these changes added to its history: who, when and why.
     *
     * @param array<string, mixed>|null $metadata
     * @param list<array<string, mixed>> $applied
     *
     * @return array<string, mixed>
     */
    public static function history(
        ?array $metadata,
        array $applied,
        Users $user,
        ?string $reason
    ): array {
        $metadata ??= [];
        $stamp = [
            'by' => $user->nameOrEmail(),
            'at' => Carbon::now()->toIso8601String(),
            'reason' => Str::trimToNull($reason),
        ];

        return [
            ...$metadata,
            self::CHANGES_KEY => [
                ...(array) ($metadata[self::CHANGES_KEY] ?? []),
                ...array_map(static fn (array $change): array => [...$change, ...$stamp], $applied),
            ],
        ];
    }

    /**
     * @param array<int|string, Data> $lines
     *
     * @return array<string, mixed>
     */
    private function add(array &$lines, DocumentLineChange $change): array
    {
        $quantity = $this->quantityOf($change) ?? 1.0;
        $line = $change->variant !== null
            ? $this->productLine($lines, $change, $quantity)
            : $this->otherLine($change, $quantity);
        $last = max([-1, ...array_map(static fn (Data $each): int => (int) $each->sort_order, $lines)]);
        $lines['new-' . ($last + 1)] = $this->with($line, ['sort_order' => $last + 1]);

        return $this->entry($change, $line, ['quantity_to' => $quantity, 'price_to' => $line->unit_price_native]);
    }

    /**
     * @param array<int|string, Data> $lines
     */
    private function productLine(array $lines, DocumentLineChange $change, float $quantity): Data
    {
        $variant = $change->variant;
        $this->assertInCatalog($variant, $this->app, $this->company);

        foreach ($lines as $line) {
            if ((int) ($line->metadata['variant_id'] ?? 0) === $variant->getId()) {
                throw new ValidationException(
                    "{$variant->sku} is already on the {$this->document}: change its quantity instead."
                );
            }
        }

        // The customer's own price when it has a portal company and a price list there, the catalog's otherwise.
        $price = $this->priceOf($change)
            ?? new VariantPriceService($this->app, $this->customer?->linkedCompany)->getPrice($variant);

        if ($price <= 0) {
            throw new ValidationException("{$variant->sku} has no price in the catalog: give one.");
        }

        return $this->line($change, [
            'description' => (string) $variant->name,
            'quantity' => $quantity,
            'unit_price_native' => $price,
            'sku' => $variant->sku,
            'metadata' => ['variant_id' => $variant->getId()],
        ]);
    }

    private function otherLine(DocumentLineChange $change, float $quantity): Data
    {
        $description = Str::trimToNull($change->description);
        $price = $this->priceOf($change);

        if ($description === null || $price === null) {
            throw new ValidationException('Say which product to add, or describe the line and give its price.');
        }

        return $this->line($change, [
            'description' => $description,
            'quantity' => $quantity,
            'unit_price_native' => $price,
        ]);
    }

    /**
     * A new line, with the tax its rate gives when the person named one.
     *
     * @param array<string, mixed> $values
     */
    private function line(DocumentLineChange $change, array $values): Data
    {
        $rate = $this->taxRateOf($change);
        $amount = Money::of($values['quantity'])->multipliedBy(Money::of($values['unit_price_native']));

        return new ($this->lineClass)(...[
            ...$values,
            ...($rate === null ? [] : [
                'tax_rate' => $rate,
                'tax_amount_native' => TaxRate::amountOn($amount, $rate),
            ]),
        ]);
    }

    /**
     * @param array<int|string, Data> $lines
     *
     * @return array<string, mixed>
     */
    private function update(array &$lines, DocumentLineChange $change): array
    {
        $id = $this->lineIdOf($lines, $change);
        $line = $lines[$id];
        $quantity = $this->quantityOf($change) ?? $line->quantity;
        $price = $this->priceOf($change) ?? $line->unit_price_native;
        $rate = $this->taxRateOf($change);

        if ($change->quantity === null && $change->unitPrice === null && $rate === null) {
            throw new ValidationException('Say the new quantity, price or tax rate of the line.');
        }

        $was = Money::of($line->quantity)->multipliedBy(Money::of($line->unit_price_native));
        $now = Money::of($quantity)->multipliedBy(Money::of($price));
        $discount = $this->sameShare($line->discount_amount_native, $was, $now);
        $taxed = $now->minus(Money::of($discount));

        $lines[$id] = $this->with($line, [
            'quantity' => $quantity,
            'unit_price_native' => $price,
            'discount_amount_native' => $discount,
            'tax_rate' => $rate ?? $line->tax_rate,
            'tax_amount_native' => $rate !== null
                ? TaxRate::amountOn($taxed, $rate)
                : $this->sameShare(
                    $line->tax_amount_native,
                    $was->minus(Money::of($line->discount_amount_native)),
                    $taxed
                ),
        ]);

        return $this->entry($change, $line, [
            'quantity_from' => $line->quantity,
            'quantity_to' => $quantity,
            'price_from' => $line->unit_price_native,
            'price_to' => $price,
        ]);
    }

    /**
     * @param array<int|string, Data> $lines
     *
     * @return array<string, mixed>
     */
    private function remove(array &$lines, DocumentLineChange $change): array
    {
        $id = $this->lineIdOf($lines, $change);
        $line = $lines[$id];
        unset($lines[$id]);

        return $this->entry(
            $change,
            $line,
            ['quantity_from' => $line->quantity, 'price_from' => $line->unit_price_native]
        );
    }

    /**
     * A line's discount and tax were worked out for what it was worth: they keep the same share of what it is
     * worth now, whether they were entered as a rate or as an amount.
     */
    private function sameShare(float $amount, BigDecimal $was, BigDecimal $now): float
    {
        return $was->isZero()
            ? $amount
            : Money::stored(Money::of($amount)->multipliedBy($now)->dividedBy($was, 6, RoundingMode::HalfUp));
    }

    /**
     * @param array<int|string, Data> $lines
     */
    private function lineIdOf(array $lines, DocumentLineChange $change): int
    {
        $id = $change->lineId ?? throw new ValidationException('Say which line to change.');

        return isset($lines[$id])
            ? $id
            : throw new ValidationException("Line {$id} is not on this {$this->document}.");
    }

    private function quantityOf(DocumentLineChange $change): ?float
    {
        return $change->quantity === null ? null : $this->positiveQuantity($change->quantity);
    }

    private function priceOf(DocumentLineChange $change): ?float
    {
        if ($change->unitPrice !== null && $change->unitPrice < 0) {
            throw new ValidationException('A price cannot be negative.');
        }

        return $change->unitPrice;
    }

    private function taxRateOf(DocumentLineChange $change): ?float
    {
        if ($change->taxRate !== null) {
            TaxRate::assertValid($change->taxRate);
        }

        return $change->taxRate;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function with(Data $line, array $values): Data
    {
        return new ($this->lineClass)(...[...$line->all(), ...$values]);
    }

    /**
     * @param array<string, float> $figures
     *
     * @return array<string, mixed>
     */
    private function entry(DocumentLineChange $change, Data $line, array $figures): array
    {
        return [
            'op' => $change->operation->value,
            'sku' => $line->sku,
            'description' => $line->description,
            'quantity_from' => null,
            'quantity_to' => null,
            'price_from' => null,
            'price_to' => null,
            ...$figures,
        ];
    }
}
