<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Str;
use Kanvas\Imports\Services\MappedCsvService;

class SplitHeaderRows
{
    private const int SCAN_ROWS = 25;
    private const int MIN_NUMBERS_IN_DATA_ROW = 2;
    private const int MIN_LABELS_IN_HEADER_ROW = 3;
    private const int MIN_STACKED_ROWS = 2;
    private const int MIN_DIGITS_IN_LONG_NUMBER = 8;
    private const array NO_VALUE_MARKERS = [
        '#value!', '#n/a', '#ref!', '#div/0!', '#name?', '#null!', '#num!', 'n/a', 'na', 'tbd', 'tba', '-', '--', '?',
    ];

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

        foreach (array_keys(array_slice($rows, 0, self::SCAN_ROWS, true)) as $dataIndex) {
            if (! $this->startsTheTable($rows, $dataIndex)) {
                continue;
            }

            $start = $this->stackStart($rows, $dataIndex);

            if (
                $dataIndex - $start >= self::MIN_STACKED_ROWS
                && $this->labelsANumberColumn($rows[$dataIndex - 1], $rows[$dataIndex])
            ) {
                return [
                    ...array_slice($rows, 0, $start),
                    $this->merge(array_slice($rows, $start, $dataIndex - $start)),
                    ...array_slice($rows, $dataIndex),
                ];
            }
        }

        return $rows;
    }

    /**
     * A cover sheet is a grid too, but its values each follow a label. An item table has a number or a code under
     * a row of titles, two numbers side by side, or two rows that start with an item and hold a number.
     *
     * @param list<list<string|null>> $rows
     */
    public function holdsItemTable(array $rows): bool
    {
        $titled = false;
        $itemRows = 0;

        foreach ($rows as $row) {
            if ($titled && $this->filledIn($row) >= 2 && $this->hasItemValue($row)) {
                return true;
            }

            $itemRows += $this->startsWithAnItem($row) ? 1 : 0;

            if ($itemRows === 2 || $this->hasNumbersSideBySide($row)) {
                return true;
            }

            $titled = $titled
                || ($this->filledIn($row) >= self::MIN_LABELS_IN_HEADER_ROW && $this->numbersIn($row) === 0);
        }

        return false;
    }

    /**
     * @param list<string|null> $row
     */
    private function startsWithAnItem(array $row): bool
    {
        $cells = $this->filledCells($row);
        $first = array_shift($cells) ?? '';

        return ($this->isNumber($first) || $this->isCodeShaped($first)) && $this->numbersIn($cells) > 0;
    }

    /**
     * @param list<string|null> $row
     */
    private function hasNumbersSideBySide(array $row): bool
    {
        $cells = $this->filledCells($row);

        return array_any(
            $cells,
            fn (string $cell, int $index): bool => $this->isNumber($cell) && $this->isNumber($cells[$index + 1] ?? '')
        );
    }

    /**
     * @param list<string|null> $row
     */
    private function hasItemValue(array $row): bool
    {
        return array_any($row, function ($cell): bool {
            $cell = Str::lowerTrim((string) $cell);

            return $this->isNumber($cell)
                || ($this->isCodeShaped($cell) && ! str_contains($cell, '@'))
                || in_array($cell, self::NO_VALUE_MARKERS, true);
        });
    }

    /**
     * @param list<list<string|null>> $rows
     */
    private function startsTheTable(array $rows, int $index): bool
    {
        if (! $this->isDataRow($rows[$index]) || ! $this->hasProductEvidence($rows[$index])) {
            return false;
        }

        $next = array_find(array_slice($rows, $index + 1), fn (array $row): bool => $this->filledIn($row) > 0);

        return $next === null || $this->isDataRow($next);
    }

    /**
     * @param list<list<string|null>> $rows
     */
    private function stackStart(array $rows, int $dataIndex): int
    {
        $start = $dataIndex;

        while ($start > 0 && $this->isLabelRow($rows[$start - 1], $rows[$dataIndex])) {
            $start--;
        }

        return $start;
    }

    /**
     * A product row holds an item code, a decimal or a long number; a header of numeric names holds none.
     *
     * @param list<string|null> $row
     */
    private function hasProductEvidence(array $row): bool
    {
        return array_any($row, function ($cell): bool {
            $cell = str_replace([',', '$'], '', trim((string) $cell));

            if ($cell === '') {
                return false;
            }

            return $this->isNumber($cell)
                ? str_contains($cell, '.') || strlen($cell) >= self::MIN_DIGITS_IN_LONG_NUMBER
                : $this->cannotBeALabel($cell);
        });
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
     * @param list<string|null> $dataRow
     */
    private function isLabelRow(array $row, array $dataRow): bool
    {
        return $this->numbersIn($row) === 0
            && ! array_any(
                $row,
                fn ($cell, $column): bool => $this->cannotBeALabel((string) $cell, (string) ($dataRow[$column] ?? ''))
            )
            && $this->filledIn($row) >= self::MIN_LABELS_IN_HEADER_ROW;
    }

    private function cannotBeALabel(string $cell, string $below = ''): bool
    {
        $cell = Str::lowerTrim($cell);

        return in_array($cell, self::NO_VALUE_MARKERS, true)
            || str_ends_with($cell, ':')
            || ($this->isCodeShaped($cell) && ! $this->isNumber($below));
    }

    private function isCodeShaped(string $cell): bool
    {
        return ! $this->isNumber($cell) && ! str_contains($cell, ' ') && strpbrk($cell, '0123456789') !== false;
    }

    /**
     * @param list<string|null> $labelRow
     * @param list<string|null> $dataRow
     */
    private function labelsANumberColumn(array $labelRow, array $dataRow): bool
    {
        return array_any(
            $dataRow,
            fn ($cell, $column): bool => $this->isNumber($cell) && trim((string) ($labelRow[$column] ?? '')) !== ''
        );
    }

    private function isNumber(mixed $cell): bool
    {
        return is_numeric(str_replace([',', '$'], '', trim((string) $cell)));
    }

    /**
     * @param list<string|null> $row
     */
    private function numbersIn(array $row): int
    {
        return count(array_filter($row, $this->isNumber(...)));
    }

    /**
     * @param list<string|null> $row
     */
    private function filledIn(array $row): int
    {
        return count($this->filledCells($row));
    }

    /**
     * @param list<string|null> $row
     * @return list<string>
     */
    private function filledCells(array $row): array
    {
        return array_values(array_filter(
            array_map(static fn ($cell): string => trim((string) $cell), $row),
            static fn (string $cell): bool => $cell !== ''
        ));
    }

    /**
     * One label per column: the stacked cells joined top to bottom, a repeated label numbered.
     *
     * @param list<list<string|null>> $stack
     * @return list<string>
     */
    private function merge(array $stack): array
    {
        $width = max(array_map('count', $stack));
        $labels = [];

        for ($column = 0; $column < $width; $column++) {
            $parts = array_filter(array_map(fn (array $row): string => trim((string) ($row[$column] ?? '')), $stack));
            $labels[] = implode(' ', $parts);
        }

        return $this->uniqueLabels($labels);
    }

    /**
     * A repeated label gets the first number that no other label of the header already uses.
     *
     * @param list<string> $labels
     * @return list<string>
     */
    private function uniqueLabels(array $labels): array
    {
        $taken = array_flip(array_map(Str::lowerTrim(...), array_filter($labels)));
        $used = [];

        foreach ($labels as $index => $label) {
            $candidate = $label;
            $number = 1;

            while (
                $label !== ''
                && (isset($used[Str::lowerTrim($candidate)]) || ($number > 1 && isset($taken[Str::lowerTrim($candidate)])))
            ) {
                $candidate = $label . ' (' . ++$number . ')';
            }

            $used[Str::lowerTrim($candidate)] = true;
            $labels[$index] = $candidate;
        }

        return $labels;
    }
}
