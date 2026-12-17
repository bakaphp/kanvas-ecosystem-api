<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Kanvas\Imports\Services\MappedCsvService;

class SplitHeaderRows
{
    private const int SCAN_ROWS = 25;
    private const int MIN_NUMBERS_IN_DATA_ROW = 2;
    private const int MIN_LABELS_IN_HEADER_ROW = 3;
    private const int MIN_STACKED_ROWS = 2;

    public function __construct(private readonly MappedCsvService $csv = new MappedCsvService())
    {
    }

    /**
     * Folds a header split over several rows into one, only when a product row would be taken for the header.
     *
     * @param list<list<string|null>> $rows
     * @return list<list<string|null>>
     */
    public function collapse(array $rows): array
    {
        if (! $this->isDataRow($this->csv->peekRows($rows, 0)['header'])) {
            return $rows;
        }

        $dataIndex = $this->firstDataRowIndex($rows);

        if ($dataIndex === null) {
            return $rows;
        }

        $start = $dataIndex;

        while ($start > 0 && $this->isLabelRow($rows[$start - 1])) {
            $start--;
        }

        if ($dataIndex - $start < self::MIN_STACKED_ROWS) {
            return $rows;
        }

        return [
            ...array_slice($rows, 0, $start),
            $this->merge(array_slice($rows, $start, $dataIndex - $start)),
            ...array_slice($rows, $dataIndex),
        ];
    }

    /**
     * @param list<list<string|null>> $rows
     */
    private function firstDataRowIndex(array $rows): ?int
    {
        foreach (array_slice($rows, 0, self::SCAN_ROWS, true) as $index => $row) {
            if ($this->isDataRow($row) && (! isset($rows[$index + 1]) || $this->isDataRow($rows[$index + 1]))) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<string|null> $row
     */
    private function isDataRow(array $row): bool
    {
        return $this->numbersIn($row) >= self::MIN_NUMBERS_IN_DATA_ROW;
    }

    /**
     * @param list<string|null> $row
     */
    private function isLabelRow(array $row): bool
    {
        return $this->numbersIn($row) === 0 && $this->filledIn($row) >= self::MIN_LABELS_IN_HEADER_ROW;
    }

    /**
     * @param list<string|null> $row
     */
    private function numbersIn(array $row): int
    {
        return count(array_filter(
            $row,
            fn ($cell): bool => is_numeric(str_replace([',', '$'], '', trim((string) $cell)))
        ));
    }

    /**
     * @param list<string|null> $row
     */
    private function filledIn(array $row): int
    {
        return count(array_filter($row, fn ($cell): bool => trim((string) $cell) !== ''));
    }

    /**
     * One label per column: the stacked cells joined top to bottom, a repeated label numbered.
     *
     * @param list<list<string|null>> $stack
     * @return list<string>
     */
    private function merge(array $stack): array
    {
        $merged = [];
        $seen = [];
        $width = max(array_map('count', $stack));

        for ($column = 0; $column < $width; $column++) {
            $parts = array_filter(array_map(fn (array $row): string => trim((string) ($row[$column] ?? '')), $stack));
            $label = implode(' ', $parts);
            $seen[$label] = ($seen[$label] ?? 0) + 1;
            $merged[] = $label !== '' && $seen[$label] > 1 ? $label . ' (' . $seen[$label] . ')' : $label;
        }

        return $merged;
    }
}
