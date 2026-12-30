<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoParseStatusEnum;

/**
 * What a customer's PO file says, before anything is matched to the catalog.
 */
final readonly class ParsedCustomerPo
{
    /**
     * @param list<ParsedCustomerPoLine> $lines
     * @param array<string, string|null> $shipTo
     * @param list<string> $warnings what looked wrong, in words a person can act on
     * @param array<string, mixed>|null $columnMap field → column, for a table
     * @param list<self> $others the further POs the same file holds
     */
    public function __construct(
        public CustomerPoParseStatusEnum $status,
        public string $format,
        public array $lines = [],
        public ?string $poNumber = null,
        public ?string $poDate = null,
        public ?string $buyerName = null,
        public ?string $buyerEmail = null,
        public ?string $buyerAddress = null,
        public array $shipTo = [],
        public ?string $notes = null,
        public array $warnings = [],
        public ?array $columnMap = null,
        public ?int $layoutId = null,
        public ?float $statedTotal = null,
        public bool $needsReadingCheck = false,
        public array $others = [],
    ) {
    }

    /** @param list<ParsedCustomerPoLine> $lines */
    public function withLines(array $lines): self
    {
        return new self(...[...get_object_vars($this), 'lines' => $lines]);
    }

    /**
     * One key per PO, whatever order they are read in: by number and customer, or with no number by what it asks.
     *
     * @param list<self> $file
     * @return list<string>
     */
    public static function keysInFile(array $file): array
    {
        return array_map(
            static fn (self $po): string => $po->poNumber === null
                ? '#' . $po->contentHash()
                : Str::lowerTrim("{$po->poNumber}|{$po->buyerKey()}"),
            $file
        );
    }

    public function buyerKey(): string
    {
        return Str::lowerTrim((string) ($this->buyerEmail ?? $this->buyerName));
    }

    private function contentHash(): string
    {
        $asked = array_map(
            static fn (ParsedCustomerPoLine $line): string => Str::lowerTrim(
                ($line->upc ?? $line->sku ?? $line->customerCode ?? $line->description)
                . "|{$line->quantity}|{$line->quantityUnit}|{$line->unitPrice}|{$line->lineTotal}"
            ),
            $this->lines
        );
        sort($asked);
        $shipTo = array_map(static fn (?string $value): string => Str::lowerTrim((string) $value), $this->shipTo);
        ksort($shipTo);

        return sha1((string) json_encode([$this->buyerKey(), $shipTo, $this->poDate, $this->statedTotal, $asked]));
    }

    public function asUnreadable(string $reason): self
    {
        return new self(...[
            ...get_object_vars($this),
            'status' => CustomerPoParseStatusEnum::UNREADABLE,
            'warnings' => [$reason, ...$this->warnings],
            'needsReadingCheck' => false,
        ]);
    }

    /** @param list<ParsedCustomerPoLine> $lines */
    public function forPoNumber(string $poNumber, array $lines): self
    {
        return new self(...[...get_object_vars($this), 'poNumber' => $poNumber, 'lines' => $lines]);
    }

    /** @param list<self> $others */
    public function withOthers(array $others): self
    {
        return new self(...[...get_object_vars($this), 'others' => $others]);
    }

    /**
     * For a reading the file does not confirm. A header value that is not in the file is dropped, so it never
     * picks the client or marks the PO as a duplicate.
     *
     * @param list<string> $problems
     * @param list<string> $unprinted property names
     */
    public function toBeCheckedByAPerson(array $problems, array $unprinted): self
    {
        $read = get_object_vars($this);

        if (in_array('buyerName', $unprinted, true)) {
            $read['shipTo'] = [...$this->shipTo, 'name' => null];
        }

        return new self(...[
            ...$read,
            ...array_fill_keys($unprinted, null),
            'status' => CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
            'warnings' => $problems,
            'needsReadingCheck' => true,
        ]);
    }

    public static function unreadable(string $format, string $reason): self
    {
        return new self(status: CustomerPoParseStatusEnum::UNREADABLE, format: $format, warnings: [$reason]);
    }

    /**
     * The header fields as the extraction models return them (see DescribesCustomerPoHeader).
     *
     * @param array<string, mixed> $header
     * @param list<ParsedCustomerPoLine> $lines
     * @param list<string> $warnings
     * @param array<string, mixed>|null $columnMap
     */
    public static function fromHeader(
        CustomerPoParseStatusEnum $status,
        string $format,
        array $header,
        array $lines,
        array $warnings = [],
        ?array $columnMap = null,
        ?int $layoutId = null,
    ): self {
        $shipTo = is_array($header['ship_to'] ?? null) ? $header['ship_to'] : [];

        return new self(
            status: $status,
            format: $format,
            lines: $lines,
            poNumber: Str::trimToNull(self::text($header['po_number'] ?? null)),
            poDate: Str::trimToNull(self::text($header['po_date'] ?? null)),
            buyerName: Str::trimToNull(self::text($header['buyer_name'] ?? null)),
            buyerEmail: Str::trimToNull(self::text($header['buyer_email'] ?? null)),
            buyerAddress: Str::trimToNull(self::text($header['buyer_address'] ?? null)),
            shipTo: array_map(fn ($value): ?string => Str::trimToNull(self::text($value)), $shipTo),
            notes: Str::trimToNull(self::text($header['notes'] ?? null)),
            warnings: $warnings,
            columnMap: $columnMap,
            layoutId: $layoutId,
            statedTotal: is_numeric($header['po_total'] ?? null) ? (float) $header['po_total'] : null,
        );
    }

    public function isParsed(): bool
    {
        return $this->status === CustomerPoParseStatusEnum::PARSED;
    }

    /**
     * @param list<string> $warnings
     */
    public function withWarnings(array $warnings): self
    {
        return new self(...[...get_object_vars($this), 'warnings' => [...$this->warnings, ...$warnings]]);
    }

    /**
     * @return list<ParsedCustomerPoLine>
     */
    public function readableLines(): array
    {
        return array_values(array_filter($this->lines, fn (ParsedCustomerPoLine $line): bool => $line->readable));
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
