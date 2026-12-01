<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Services;

use Baka\Support\Str;
use Baka\Support\TempFile;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Imports\Services\MappedCsvService;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use Throwable;

/**
 * Reads one column out of an uploaded table (CSV or spreadsheet) on the server, so a list of any length
 * can feed a lookup without passing through a model's prompt.
 *
 * A spreadsheet is read from its first sheet with the header on row 1, and only the cells asked for are
 * loaded: PhpSpreadsheet builds an object per cell, so loading a wide sheet whole to use one column is
 * what would run a worker out of memory.
 */
class FileColumnReader
{
    public const int MAX_ROWS = 50_000;
    public const int MAX_BYTES = 10 * 1024 * 1024;

    private const int MAX_HEADER_COLUMNS = 200;
    private const int SAMPLE_ROWS = 3;

    public function __construct(
        private readonly MappedCsvService $csv = new MappedCsvService(),
        private readonly FileTextExtractor $extractor = new FileTextExtractor(),
    ) {
    }

    public function bytesOf(Filesystem $file): string
    {
        if ((int) $file->size > self::MAX_BYTES) {
            throw new ValidationException($this->tooLargeMessage());
        }

        $bytes = FilesystemServices::readBytes($file);

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ValidationException($this->tooLargeMessage());
        }

        return $bytes;
    }

    /**
     * Column names, the first rows and the row count, for showing what a file is without showing the file.
     * Only those rows are parsed, so a file too long to read a column from can still be described. Null
     * when the bytes are not a table: prose with commas in it has no row that lines up with the next.
     *
     * @return array{headers: list<string>, sample_rows: list<list<string>>, rows: int}|null
     */
    public function preview(string $bytes): ?array
    {
        try {
            $format = $this->tableFormat($bytes);

            if (FileTextExtractor::isSpreadsheet($format)) {
                $preview = $this->spreadsheetPreview($bytes, $format);
            } else {
                $peek = $this->csv->peek($bytes);
                $preview = [
                    'headers' => $peek['header'],
                    'sample_rows' => $peek['sample_rows'],
                    'rows' => $peek['rows'],
                ];
            }
        } catch (Throwable) {
            return null;
        }

        $width = count($preview['headers']);
        $rowsLineUp = $preview['sample_rows'] !== []
            && array_all($preview['sample_rows'], fn (array $row): bool => count($row) === $width);

        return $width > 1 && $rowsLineUp ? $preview : null;
    }

    /**
     * One value per row, in file order, blanks included so the list still lines up with the file.
     *
     * @return list<string>
     */
    public function column(string $bytes, string $column): array
    {
        $format = $this->tableFormat($bytes);

        if (FileTextExtractor::isSpreadsheet($format)) {
            return $this->spreadsheetColumn($bytes, $format, $column);
        }

        $rows = $this->csvRows($bytes);
        $header = $this->headerNamed(array_keys($rows[0] ?? []) ?: $this->csv->peek($bytes)['header'], $column);

        return array_map(fn (array $row): string => $row[$header] ?? '', $rows);
    }

    private function tableFormat(string $bytes): string
    {
        $format = $this->extractor->formatOf($bytes);

        if ($format === null || in_array($format, ['pdf', 'docx', 'json', 'ndjson', 'xml'], true)) {
            throw new ValidationException(
                'That file is not a table. Reading a column needs a CSV or a spreadsheet (xlsx, xls, ods).',
            );
        }

        return $format;
    }

    /**
     * @return list<array<string, string>>
     */
    private function csvRows(string $bytes): array
    {
        try {
            $rows = $this->csv->rowsUnderLikelyHeader($bytes);
        } catch (Throwable $e) {
            throw new ValidationException('The file could not be read as a table: ' . $e->getMessage());
        }

        $this->assertRowCount(count($rows));

        return $rows;
    }

    /**
     * @return array{headers: list<string>, sample_rows: list<list<string>>, rows: int}
     */
    private function spreadsheetPreview(string $bytes, string $format): array
    {
        $read = function (IReader $reader, string $path, array $sheet): array {
            $head = $this->readRange(
                $reader,
                $path,
                $sheet,
                fn (string $column, int $row): bool => $row <= self::SAMPLE_ROWS + 1
                    && Coordinate::columnIndexFromString($column) <= self::MAX_HEADER_COLUMNS,
            );
            $headers = $this->trimRow($head[0] ?? []);
            $width = count($headers);

            return [
                'headers' => $headers,
                'sample_rows' => array_map(
                    fn (array $row): array => array_slice($this->cells($row), 0, $width),
                    array_slice($head, 1),
                ),
                'rows' => max(0, $sheet['rows'] - 1),
            ];
        };

        return $this->withSpreadsheet(
            $bytes,
            $format,
            enforceRowLimit: false,
            read: $read,
        );
    }

    /**
     * @return list<string>
     */
    private function spreadsheetColumn(string $bytes, string $format, string $column): array
    {
        $read = function (IReader $reader, string $path, array $sheet) use ($column): array {
            $headers = $this->trimRow($this->readRange(
                $reader,
                $path,
                $sheet,
                fn (string $letter, int $row): bool => $row === 1
                    && Coordinate::columnIndexFromString($letter) <= self::MAX_HEADER_COLUMNS,
            )[0] ?? []);

            $index = array_search($this->headerNamed($headers, $column), $headers, true);
            $letter = Coordinate::stringFromColumnIndex((int) $index + 1);

            $values = array_map(
                fn (array $row): string => $this->cells($row)[$index] ?? '',
                array_slice(
                    $this->readRange(
                        $reader,
                        $path,
                        $sheet,
                        fn (string $cell, int $row): bool => $cell === $letter,
                    ),
                    1,
                ),
            );

            // A sheet's range reaches past its data through formatting alone; those rows are not rows.
            while ($values !== [] && end($values) === '') {
                array_pop($values);
            }

            return $values;
        };

        return $this->withSpreadsheet(
            $bytes,
            $format,
            enforceRowLimit: true,
            read: $read,
        );
    }

    /**
     * @template T
     * @param callable(IReader, string, array{name: string, rows: int}): T $read
     * @return T
     */
    private function withSpreadsheet(
        string $bytes,
        string $format,
        bool $enforceRowLimit,
        callable $read
    ): mixed {
        return TempFile::using(function (string $path) use ($bytes, $format, $enforceRowLimit, $read): mixed {
            file_put_contents($path, $bytes);

            try {
                $reader = IOFactory::createReader(match ($format) {
                    'xls' => 'Xls',
                    'ods' => 'Ods',
                    default => 'Xlsx',
                });
                $reader->setReadDataOnly(true);

                $info = $reader->listWorksheetInfo($path)[0] ?? null;
            } catch (Throwable $e) {
                throw new ValidationException('The spreadsheet could not be opened: ' . $e->getMessage());
            }

            if ($info === null) {
                throw new ValidationException('The spreadsheet has no sheets.');
            }

            $rows = (int) ($info['totalRows'] ?? 0);

            if ($enforceRowLimit) {
                $this->assertRowCount($rows - 1);
            }

            $reader->setLoadSheetsOnly([(string) $info['worksheetName']]);

            return $read($reader, $path, ['name' => (string) $info['worksheetName'], 'rows' => $rows]);
        }, $format);
    }

    /**
     * @param array{name: string, rows: int} $sheet
     * @param callable(string, int): bool $wanted
     * @return list<array<int, mixed>>
     */
    private function readRange(IReader $reader, string $path, array $sheet, callable $wanted): array
    {
        $reader->setReadFilter(new class ($wanted) implements IReadFilter {
            /**
             * @param callable(string, int): bool $wanted
             */
            public function __construct(
                private $wanted,
            ) {
            }

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return ($this->wanted)($columnAddress, $row);
            }
        });

        $book = $reader->load($path);

        try {
            return array_values($book->getSheetByName($sheet['name'])?->toArray() ?? []);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /**
     * @param array<int, mixed> $row
     * @return list<string>
     */
    private function cells(array $row): array
    {
        return array_map(fn ($cell): string => trim((string) $cell), array_values($row));
    }

    /**
     * @param array<int, mixed> $row
     * @return list<string>
     */
    private function trimRow(array $row): array
    {
        $cells = $this->cells($row);

        while ($cells !== [] && end($cells) === '') {
            array_pop($cells);
        }

        return $cells;
    }

    /**
     * Whoever names the column read it off a screen, so "email" finds "Email" and "Area" finds "Área".
     *
     * @param list<string> $headers
     */
    private function headerNamed(array $headers, string $name): string
    {
        $wanted = $this->fold($name);

        foreach ($headers as $header) {
            if ($this->fold($header) === $wanted) {
                return $header;
            }
        }

        throw new ValidationException(sprintf(
            'The file has no column "%s". Its columns are: %s.',
            $name,
            implode(', ', array_filter($headers, fn (string $header): bool => $header !== '')),
        ));
    }

    private function fold(string $value): string
    {
        return Str::lowerTrim(Str::ascii($value));
    }

    private function assertRowCount(int $rows): void
    {
        if ($rows > self::MAX_ROWS) {
            throw new ValidationException(sprintf(
                'The file has %d rows; a column can be read from files of up to %d. Split the file and run each part.',
                $rows,
                self::MAX_ROWS,
            ));
        }
    }

    private function tooLargeMessage(): string
    {
        return sprintf(
            'The file is larger than %d MB, the most a column can be read from.',
            self::MAX_BYTES / 1024 / 1024,
        );
    }
}
