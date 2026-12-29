<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Number;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoLineStatusEnum;
use Kanvas\Scribe\SalesOrders\Services\Concerns\BuildsDifferences;

/**
 * The review of a customer PO the intake read: there is no quote to compare it with, so it is compared with the
 * catalog and the client's prices. Each line that could not be matched, priced as asked, or counted for sure is a
 * difference in the shape ReviewSalesOrderAction writes, keyed by the PO's own line number. Confirming the sales
 * order then needs every one of them clarified, exactly as for a PO checked against its quote.
 *
 * `po_value` is what the customer wrote; `quote_value` is what we would sell.
 */
class CustomerPoReviewService
{
    use BuildsDifferences;

    public const string SOURCE = 'customer_po_intake';
    public const string FILE_READING_KEY = 'file_reading';
    public const string PRICES_UNVERIFIED_KEY = 'prices_unverified';

    /**
     * A line's difference is keyed by the line's number on the PO and what differs: product, unreadable,
     * unit_price, no_price, quantity or stock.
     */
    public static function key(int $position, string $what): string
    {
        return "line_{$position}_{$what}";
    }

    /**
     * Null for a difference that is not a line's.
     */
    public static function positionOf(string $key): ?int
    {
        return preg_match('/^line_(\d+)_/', $key, $found) === 1 ? (int) $found[1] : null;
    }

    /**
     * The differences of a line with no product yet. A written answer does not settle them: the line needs a
     * product, or to be dropped.
     *
     * @return list<string>
     */
    public static function productKeys(int $position): array
    {
        return [self::key($position, 'product'), self::key($position, 'unreadable')];
    }

    public static function isPrice(string $key): bool
    {
        $position = self::positionOf($key);

        return $position !== null && $key === self::key($position, 'unit_price');
    }

    /** Whether a price we would quote the customer is still in question. */
    public static function leavesAPriceUnsettled(string $key): bool
    {
        $position = self::positionOf($key);

        return $key === self::PRICES_UNVERIFIED_KEY
            || self::isPrice($key)
            || ($position !== null && $key === self::key($position, 'no_price'));
    }

    public static function isStock(string $key): bool
    {
        return preg_match('/^line_\d+_stock(?:_\d+)?$/', $key) === 1;
    }

    /** A shortage whose terms changed takes a new key, so an answer given on the old ones is refused. */
    public static function nextStockKey(string $key): string
    {
        preg_match('/^(line_\d+_stock)(?:_(\d+))?$/', $key, $found);

        return $found[1] . '_' . ((int) ($found[2] ?? 1) + 1);
    }

    /** Accepting a shortage, or a doubtful file reading, is never part of an answer that does not name it. */
    public static function needsItsOwnAnswer(string $key): bool
    {
        return $key === self::FILE_READING_KEY || self::isStock($key);
    }

    public static function needsAProduct(string $key): bool
    {
        $position = self::positionOf($key);

        return $position !== null && in_array($key, self::productKeys($position), true);
    }

    /**
     * @param list<MatchedCustomerPoLine> $lines
     * @param list<string> $readingDoubts why the file does not confirm what was read
     * @return array{source: string, agreement: array<never>, differences: list<array<string, mixed>>}
     */
    public function review(array $lines, bool $pricesVerified, array $readingDoubts = []): array
    {
        $differences = [];

        if ($readingDoubts !== []) {
            $differences[] = $this->difference(
                self::FILE_READING_KEY,
                'File reading',
                null,
                'Compare the order with the file. ' . implode(' ', $readingDoubts)
            );
        }

        foreach ($lines as $line) {
            array_push($differences, ...$this->lineDifferences($line));
        }

        if (! $pricesVerified) {
            $differences[] = $this->difference(
                self::PRICES_UNVERIFIED_KEY,
                'Client prices',
                null,
                'The client is not linked to the ERP: prices are the default ones'
            );
        }

        return [
            'source' => self::SOURCE,
            'agreement' => [],
            'differences' => $differences,
        ];
    }

    /**
     * The differences in the words a person reads them in. The stored shape is the one a PO checked against its
     * quote uses, and "quote" is wrong here: the other side is our catalog and the client's prices.
     *
     * @param list<array<string, mixed>> $differences
     * @return list<array{key: string, what: string, customer_wrote: ?string, we_have: ?string, resolution: ?string}>
     */
    public static function forReader(array $differences): array
    {
        return array_map(
            static fn (array $difference): array => [
                'key' => $difference['key'],
                'what' => $difference['field'],
                'customer_wrote' => $difference['po_value'],
                'we_have' => $difference['quote_value'],
                'resolution' => $difference['resolution'] ?? null,
            ],
            $differences,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lineDifferences(MatchedCustomerPoLine $line): array
    {
        $position = $line->line->position;
        $label = "Line {$position}";
        $asWritten = $this->asWritten($line);

        if (in_array('unreadable', $line->flags, true)) {
            return [
                $this->difference(
                    self::key($position, 'unreadable'),
                    $label,
                    $asWritten,
                    null
                ),
            ];
        }

        if (! $line->isMatched()) {
            return [
                $this->difference(
                    self::key($position, 'product'),
                    "{$label} product",
                    $asWritten,
                    $this->candidates($line)
                ),
            ];
        }

        $found = [];

        if (in_array('price_mismatch', $line->flags, true)) {
            $found[] = $this->difference(
                self::key($position, 'unit_price'),
                "{$label} unit price",
                Number::withoutTrailingZeros((float) $line->requestedEachPrice),
                Number::withoutTrailingZeros((float) $line->price),
            );
        }

        if (in_array('price_missing', $line->flags, true)) {
            $found[] = $this->difference(
                self::key($position, 'no_price'),
                "{$label} price",
                $line->requestedEachPrice === null ? null : Number::withoutTrailingZeros($line->requestedEachPrice),
                'no price in the catalog for this client',
            );
        }

        if (array_intersect(CustomerPoLineStatusEnum::STOCK_FLAGS, $line->flags) !== []) {
            $found[] = [
                ...$this->difference(
                    self::key($position, 'stock'),
                    "{$label} stock",
                    $this->asked($line->line),
                    Number::withoutTrailingZeros($line->allocated) . ' of '
                        . Number::withoutTrailingZeros((float) $line->eaches) . ' each in stock',
                ),
                'checked' => [(float) $line->eaches, (float) $line->allocated, $line->warehouseId],
            ];
        }

        $why = array_filter([
            in_array('pack_guessed', $line->flags, true) ? 'pack size assumed' : null,
            in_array('not_a_multiple_of_moq', $line->flags, true)
                ? 'sold in multiples of ' . Number::withoutTrailingZeros((float) $line->minimumOrderQuantity)
                : null,
        ]);

        if ($why !== []) {
            $found[] = $this->difference(
                self::key($position, 'quantity'),
                "{$label} quantity",
                $this->asked($line->line),
                Number::withoutTrailingZeros((float) $line->eaches) . ' each, ' . implode(', ', $why),
            );
        }

        return $found;
    }

    private function candidates(MatchedCustomerPoLine $line): ?string
    {
        if ($line->candidates === []) {
            return null;
        }

        return count($line->candidates) . ' products share this code, say which one: ' . implode(' · ', array_map(
            static fn (Variants $variant): string => "{$variant->sku} ({$variant->name})",
            $line->candidates,
        ));
    }

    private function asWritten(MatchedCustomerPoLine $matched): string
    {
        $line = $matched->line;
        $parts = array_filter([$line->customerCode, $line->upc, $line->sku, $line->description, $this->asked($line)]);

        return $parts === []
            ? implode(' | ', array_map('strval', array_filter($line->raw)))
            : implode(' · ', $parts);
    }

    /**
     * The quantity as the customer wrote it, with its unit: "2 boxes - 6 items".
     */
    private function asked(ParsedCustomerPoLine $line): ?string
    {
        return $line->quantity === null
            ? null
            : trim(Number::withoutTrailingZeros($line->quantity) . ' ' . ($line->quantityUnit ?? ''));
    }
}
