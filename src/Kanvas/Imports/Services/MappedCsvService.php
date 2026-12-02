<?php

declare(strict_types=1);

namespace Kanvas\Imports\Services;

use Baka\Support\DateHelper;
use Baka\Support\Str;
use Baka\Support\TempFile;
use Illuminate\Support\Carbon;
use Kanvas\Filesystem\Services\CsvReaderService;

/**
 * Reads an exported CSV through an import-template mapping without knowing what the rows mean: finds the
 * header line (portals print account or company details above it), keys every row by it, and turns the
 * text a mapping resolves into numbers and dates. The bank-statement and the WebPOS issued-e-CF parsers
 * both sit on it; what a row becomes is theirs.
 *
 * The `*Rows()` methods do the same on rows already read (a spreadsheet's first sheet), so header
 * detection and keying exist once for every tabular format.
 */
class MappedCsvService
{
    private const int HEADER_SCAN_LINES = 25;
    private const int SAMPLE_ROWS = 3;

    /**
     * @param array<string, mixed> $mapping
     */
    public function matches(string $contents, array $mapping): bool
    {
        $rows = $this->scanRows($this->lines($contents));

        return $this->headerRowIndex($rows, $this->referencedColumns($mapping)) !== null;
    }

    /**
     * Rows keyed by the header the mapping needs, in file order; null when no line holds every column it reads.
     *
     * @param array<string, mixed> $mapping
     * @return list<array<string, string>>|null
     */
    public function rowsUnderHeader(string $contents, array $mapping): ?array
    {
        $lines = $this->lines($contents);
        $headerIndex = $this->headerRowIndex($this->scanRows($lines), $this->referencedColumns($mapping));

        return $headerIndex === null ? null : $this->records(array_slice($lines, $headerIndex));
    }

    /**
     * {@see rowsUnderHeader()} for rows already read.
     *
     * @param list<list<string|null>> $rows
     * @param array<string, mixed> $mapping
     * @return list<array<string, string>>|null
     */
    public function recordsUnderHeader(array $rows, array $mapping): ?array
    {
        $rows = $this->withoutEmptyRows($rows);
        $headerIndex = $this->headerRowIndex($rows, $this->referencedColumns($mapping));

        return $headerIndex === null ? null : $this->keyByHeader(array_slice($rows, $headerIndex));
    }

    /**
     * Every row under the likely header, keyed by it, for a caller that names a column instead of a mapping.
     *
     * @return list<array<string, string>>
     */
    public function rowsUnderLikelyHeader(string $contents): array
    {
        $lines = $this->lines($contents);

        return $lines === []
            ? []
            : $this->records(array_slice($lines, $this->widestRowIndex($this->scanRows($lines))));
    }

    /**
     * The likely header, a few rows under it and how many rows follow it, for a file no mapping recognises.
     * Only the sampled lines are parsed, so this costs the same on a file of any length.
     *
     * @return array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>, rows: int}
     */
    public function peek(string $contents, int $sampleRows = self::SAMPLE_ROWS): array
    {
        $lines = $this->lines($contents);
        $headerIndex = $this->widestRowIndex($this->scanRows($lines));

        return [
            ...$this->sample(
                $this->rawRecords(array_slice($lines, $headerIndex, $sampleRows + 1)),
                $this->rawRecords(array_slice($lines, 0, $headerIndex)),
            ),
            'rows' => max(0, count($lines) - $headerIndex - 1),
        ];
    }

    /**
     * {@see peek()} for rows already read. `preamble` is what sits above the header (a PO's number and
     * date, an account banner).
     *
     * @param list<list<string|null>> $rows
     * @return array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>}
     */
    public function peekRows(array $rows, int $sampleRows = self::SAMPLE_ROWS): array
    {
        $rows = $this->withoutEmptyRows($rows);
        $headerIndex = $this->widestRowIndex($rows);

        return $this->sample(array_slice($rows, $headerIndex, $sampleRows + 1), array_slice($rows, 0, $headerIndex));
    }

    /**
     * Columns a mapping reads, i.e. what a file must contain for the mapping to apply. `_const` and `extra.`
     * values name no column.
     *
     * @param array<string, mixed> $mapping
     * @return list<string>
     */
    public function referencedColumns(array $mapping): array
    {
        $columns = [];

        foreach ($mapping as $value) {
            array_push($columns, ...$this->columnsIn($value));
        }

        return array_values(array_unique($columns));
    }

    /**
     * "RD$ 1,234.56", "(1.234,56)", "1234.56-", "US$1,000" → signed float. The thousands separator is
     * whichever of . and , is not the decimal one.
     */
    public static function number(?string $text, string $decimalSeparator = '.'): ?float
    {
        if ($text === null) {
            return null;
        }

        $negative = str_contains($text, '(') || str_ends_with(trim($text), '-') || str_starts_with(trim($text), '-');
        $thousands = $decimalSeparator === ',' ? '.' : ',';
        $clean = str_replace($thousands, '', $text);
        $clean = preg_replace('/[^0-9' . preg_quote($decimalSeparator, '/') . ']/', '', $clean);
        $clean = str_replace($decimalSeparator, '.', (string) $clean);

        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }

        return $negative ? -(float) $clean : (float) $clean;
    }

    /**
     * An exact format when the mapping names one; otherwise a strict parse that refuses a date that does not exist.
     */
    public static function date(string $text, ?string $format): ?Carbon
    {
        if ($format !== null) {
            $parsed = DateHelper::parseExact($text, $format);

            return $parsed === null ? null : Carbon::instance($parsed);
        }

        return DateHelper::parseCarbonStrict($text)?->startOfDay();
    }

    /**
     * @return list<string>
     */
    private function columnsIn(mixed $value): array
    {
        if (is_string($value)) {
            return $value === '' || str_starts_with($value, '_') || str_starts_with($value, 'extra.') ? [] : [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $columns = [];
        foreach (['$concat', '$coalesce'] as $operator) {
            foreach ((array) ($value[$operator] ?? []) as $part) {
                array_push($columns, ...$this->columnsIn($part));
            }
        }

        if (array_key_exists('$map', $value)) {
            array_push($columns, ...$this->columnsIn($value['$map']));
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function lines(string $contents): array
    {
        // Portals still export Windows-1252; a mapping written with "Descripción" must match it.
        $contents = Str::toUtf8(Str::stripBom($contents));

        return array_values(array_filter(
            preg_split('/\r\n|\r|\n/', $contents) ?: [],
            fn (string $line): bool => trim($line, " \t,;") !== '',
        ));
    }

    /**
     * Each of the first lines parsed on its own: a banner above the table must not decide the delimiter of
     * the line under test.
     *
     * @param list<string> $lines
     * @return list<list<string|null>>
     */
    private function scanRows(array $lines): array
    {
        return array_map(
            fn (string $line): array => $this->rawRecords([$line])[0] ?? [],
            array_slice($lines, 0, self::HEADER_SCAN_LINES),
        );
    }

    /**
     * @param list<list<string|null>> $rows
     * @param list<string> $columns
     */
    private function headerRowIndex(array $rows, array $columns): ?int
    {
        if ($columns === []) {
            return null;
        }

        foreach (array_slice($rows, 0, self::HEADER_SCAN_LINES) as $index => $row) {
            $cells = array_map(fn ($cell): string => Str::lowerTrim((string) $cell), $row);

            $missing = array_filter($columns, fn (string $column): bool => ! in_array(Str::lowerTrim($column), $cells, true));

            if ($missing === []) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<list<string|null>> $rows
     */
    private function widestRowIndex(array $rows): int
    {
        $best = 0;
        $bestWidth = 0;

        foreach (array_slice($rows, 0, self::HEADER_SCAN_LINES) as $index => $row) {
            $width = count(array_filter($row, fn ($cell): bool => trim((string) $cell) !== ''));

            if ($width > $bestWidth) {
                $best = $index;
                $bestWidth = $width;
            }
        }

        return $best;
    }

    /**
     * @param list<list<string|null>> $records the header first
     * @param list<list<string|null>> $preamble the rows above the header
     * @return array{header: list<string>, sample_rows: list<list<string>>, preamble: list<list<string>>}
     */
    private function sample(array $records, array $preamble): array
    {
        $trimmed = fn (array $record): array => array_map(fn ($cell): string => trim((string) $cell), $record);

        return [
            'header' => $trimmed($records[0] ?? []),
            'sample_rows' => array_map($trimmed, array_slice($records, 1)),
            'preamble' => array_map($trimmed, $preamble),
        ];
    }

    /**
     * Rows keyed by the first one. A short row is padded with empty cells, cells past the header dropped.
     *
     * @param list<list<string|null>> $rows
     * @return list<array<string, string>>
     */
    private function keyByHeader(array $rows): array
    {
        $header = array_map(fn ($cell): string => trim((string) $cell), array_shift($rows) ?? []);
        $width = count($header);

        return array_map(
            fn (array $row): array => array_combine(
                $header,
                array_map(
                    fn ($cell): string => trim((string) $cell),
                    array_pad(array_slice($row, 0, $width), $width, null)
                ),
            ),
            $rows,
        );
    }

    /**
     * @param list<list<string|null>> $rows
     * @return list<list<string|null>>
     */
    private function withoutEmptyRows(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            fn (array $row): bool => array_filter($row, fn ($cell): bool => trim((string) $cell) !== '') !== [],
        ));
    }

    /**
     * Rows keyed by the header line, which must be first.
     *
     * @param list<string> $lines
     * @return list<array<string, string>>
     */
    private function records(array $lines): array
    {
        return TempFile::using(function (string $path) use ($lines): array {
            file_put_contents($path, implode("\n", $lines));
            $reader = CsvReaderService::fromPath($path);
            $reader->setHeaderOffset(0);

            $header = array_map(fn ($column): string => trim((string) $column), $reader->getHeader());
            $rows = [];

            foreach ($reader->getRecords($header) as $record) {
                $rows[] = array_map(fn ($cell): string => trim((string) $cell), $record);
            }

            return $rows;
        }, 'csv');
    }

    /**
     * @param list<string> $lines
     * @return list<list<string|null>>
     */
    private function rawRecords(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        return TempFile::using(function (string $path) use ($lines): array {
            file_put_contents($path, implode("\n", $lines));

            return array_values(iterator_to_array(CsvReaderService::fromPath($path)->getRecords(), false));
        }, 'csv');
    }
}
