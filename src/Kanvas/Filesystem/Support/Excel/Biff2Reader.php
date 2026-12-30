<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Support\Excel;

use Generator;
use Override;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\BaseReader;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Reader\Xls\ErrorCode;
use PhpOffice\PhpSpreadsheet\Shared\CodePage;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel 2.x (BIFF2): bare records with no OLE container, which PhpSpreadsheet's Xls reader cannot open. */
final class Biff2Reader extends BaseReader
{
    private const string SHEET_NAME = 'Worksheet';
    private const int INTEGER = 0x0002;
    private const int NUMBER = 0x0003;
    private const int LABEL = 0x0004;
    private const int BOOLEAN_OR_ERROR = 0x0005;
    private const int FORMULA = 0x0006;
    private const int FORMULA_TEXT = 0x0007;
    private const int END_OF_FILE = 0x000A;
    private const int FORMAT = 0x001E;
    private const int DATE_MODE = 0x0022;
    private const int PASSWORD = 0x002F;
    private const int CODE_PAGE = 0x0042;
    private const array CELL_RECORDS = [
        self::INTEGER,
        self::NUMBER,
        self::LABEL,
        self::BOOLEAN_OR_ERROR,
        self::FORMULA,
    ];
    /** What each record has to hold for the bytes read from it; a text checks its own length. */
    private const array MINIMUM_BYTES = [
        self::INTEGER => 9,
        self::NUMBER => 15,
        self::LABEL => 8,
        self::BOOLEAN_OR_ERROR => 9,
        self::FORMULA => 15,
        self::FORMULA_TEXT => 1,
        self::FORMAT => 1,
        self::DATE_MODE => 1,
        self::CODE_PAGE => 2,
    ];
    /** A cell record holds its row, column and three attribute bytes before the value. */
    private const int VALUE_OFFSET = 7;
    private const int DAYS_BETWEEN_DATE_SYSTEMS = 1462;

    public static function matches(string $bytes): bool
    {
        return str_starts_with($bytes, "\x09\x00\x04\x00") && substr($bytes, 6, 2) === "\x10\x00";
    }

    #[Override]
    public function canRead(string $filename): bool
    {
        $this->openFile($filename);
        $head = (string) fread($this->fileHandle, 8);
        fclose($this->fileHandle);

        return self::matches($head);
    }

    #[Override]
    public function listWorksheetInfo(string $filename): array
    {
        $rows = 0;
        $columns = 0;

        foreach ($this->cells($filename) as $cell) {
            $rows = max($rows, $cell['row']);
            $columns = max($columns, $cell['column']);
        }

        return [[
            'worksheetName' => self::SHEET_NAME,
            'lastColumnLetter' => Coordinate::stringFromColumnIndex(max(1, $columns)),
            'lastColumnIndex' => max(0, $columns - 1),
            'totalRows' => $rows,
            'totalColumns' => $columns,
            'sheetState' => Worksheet::SHEETSTATE_VISIBLE,
        ]];
    }

    #[Override]
    protected function loadSpreadsheetFromFile(string $filename): Spreadsheet
    {
        $book = $this->newSpreadsheet();
        $sheet = $book->getActiveSheet();

        foreach ($this->cells($filename) as $cell) {
            $column = Coordinate::stringFromColumnIndex($cell['column']);

            if (
                ($cell['value'] === '' && ! $this->getReadEmptyCells())
                || ! $this->getReadFilter()->readCell($column, $cell['row'], self::SHEET_NAME)
            ) {
                continue;
            }

            $coordinate = $column . $cell['row'];
            $value = $cell['value'];
            $sheet->getCell($coordinate)->setValueExplicit(
                $value instanceof CellError ? $value->code : $value,
                match (true) {
                    $value instanceof CellError => DataType::TYPE_ERROR,
                    is_string($value) => DataType::TYPE_STRING,
                    is_bool($value) => DataType::TYPE_BOOL,
                    default => DataType::TYPE_NUMERIC,
                }
            );

            // The format is what turns a serial number back into a date.
            if (! $this->getReadDataOnly() && $cell['format'] !== NumberFormat::FORMAT_GENERAL) {
                $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($cell['format']);
            }
        }

        return $book;
    }

    /**
     * @return Generator<int, array{row: int, column: int, format: string, value: int|float|string|bool|CellError}>
     */
    private function cells(string $filename): Generator
    {
        $formats = [];
        $position = null;
        $encoding = 'CP1252';
        $countsFrom1904 = false;

        foreach ($this->records($filename) as $type => $data) {
            if (strlen($data) < (self::MINIMUM_BYTES[$type] ?? 0)) {
                throw new ReaderException('The workbook has a record that is too short.');
            }

            if ($type === self::PASSWORD) {
                throw new ReaderException('The workbook is password protected.');
            }

            if ($type === self::CODE_PAGE) {
                $encoding = CodePage::numberToName(unpack('v', $data)[1]);

                continue;
            }

            if ($type === self::DATE_MODE) {
                $countsFrom1904 = ord($data[0]) === 1;

                continue;
            }

            if ($type === self::FORMAT) {
                $formats[] = $this->text($data, 0, $encoding);

                continue;
            }

            if (in_array($type, self::CELL_RECORDS, true)) {
                $at = unpack('vrow/vcolumn', $data);
                $position = [
                    'row' => $at['row'] + 1,
                    'column' => $at['column'] + 1,
                    'format' => $formats[ord($data[5]) & 0x3F] ?? NumberFormat::FORMAT_GENERAL,
                ];
            }

            $value = match ($type) {
                self::INTEGER => unpack('v', $data, self::VALUE_OFFSET)[1],
                self::NUMBER => unpack('e', $data, self::VALUE_OFFSET)[1],
                self::LABEL => $this->text($data, self::VALUE_OFFSET, $encoding),
                self::BOOLEAN_OR_ERROR => $this->booleanOrError(ord($data[self::VALUE_OFFSET]), ord($data[8]) === 1),
                self::FORMULA => $this->formulaResult($data),
                self::FORMULA_TEXT => $this->text($data, 0, $encoding),
                default => null,
            };

            if ($value !== null && $position !== null) {
                // Shifted here: toArray() formats every workbook from the 1900 base.
                if ($countsFrom1904
                    && (is_int($value) || is_float($value))
                    && $this->showsADate($position['format'], $value)
                ) {
                    $value += self::DAYS_BETWEEN_DATE_SYSTEMS;
                }

                yield [...$position, 'value' => $value];
            }
        }
    }

    /** A raw read and an elapsed time ([h]:mm) keep the stored number. */
    private function showsADate(string $format, float $value): bool
    {
        if ($this->getReadDataOnly()) {
            return false;
        }

        // Quoted or escaped text is not a token, and each sign has its own section.
        $sections = explode(';', (string) preg_replace('/"[^"]*"|\\\\./', '', $format));
        $section = $sections[0];
        $firstBySign = isset($sections[2]) ? $value > 0 : $value >= 0;
        if (isset($sections[1]) && ! $this->matchesSection($section, $value, $firstBySign)) {
            $section = $sections[1];
            if (isset($sections[2]) && ! $this->matchesSection($section, $value, $value < 0)) {
                $section = $sections[2];
            }
        }

        $tokens = (string) preg_replace('/\[[^]]*\]/', '', $section);

        return preg_match('/\[[hms]+\]/i', $section) === 0
            && Date::isDateTimeFormatCode($tokens)
            && preg_match('/[yd]|(?<![:m])m++(?!:)/i', $tokens) === 1;
    }

    private function matchesSection(string $section, float $value, bool $default): bool
    {
        if (preg_match('/\[(<=|>=|<>|=|<|>)([+-]?[\d.]+(?:E[+-]?\d+)?)\]/i', $section, $condition) !== 1) {
            return $default;
        }

        $threshold = (float) $condition[2];

        return match ($condition[1]) {
            '<' => $value < $threshold,
            '>' => $value > $threshold,
            '<=' => $value <= $threshold,
            '>=' => $value >= $threshold,
            '=' => $value === $threshold,
            '<>' => $value !== $threshold,
        };
    }

    /**
     * A file that stops before its end record is refused, so a cut upload never reads as a shorter table.
     *
     * @return Generator<int, string> record type → data
     */
    private function records(string $filename): Generator
    {
        $this->openFile($filename);

        try {
            while (strlen($header = (string) fread($this->fileHandle, 4)) === 4) {
                ['type' => $type, 'length' => $length] = unpack('vtype/vlength', $header);

                if ($type === self::END_OF_FILE) {
                    return;
                }

                $data = $length === 0 ? '' : (string) fread($this->fileHandle, $length);

                if (strlen($data) < $length) {
                    break;
                }

                yield $type => $data;
            }

            throw new ReaderException('The workbook is cut short.');
        } finally {
            fclose($this->fileHandle);
        }
    }

    /** One length byte, then single-byte characters. */
    private function text(string $data, int $offset, string $encoding): string
    {
        $length = ord($data[$offset]);

        if (strlen($data) <= $offset + $length) {
            throw new ReaderException('The workbook has a text that is cut short.');
        }

        return StringHelper::convertEncoding(substr($data, $offset + 1, $length), 'UTF-8', $encoding);
    }

    /** Null for a text result, which arrives in the record after it. */
    private function formulaResult(string $data): float|bool|CellError|null
    {
        if (substr($data, self::VALUE_OFFSET + 6, 2) !== "\xFF\xFF") {
            return unpack('e', $data, self::VALUE_OFFSET)[1];
        }

        $kind = ord($data[self::VALUE_OFFSET]);

        return $kind === 1 || $kind === 2
            ? $this->booleanOrError(ord($data[self::VALUE_OFFSET + 2]), $kind === 2)
            : null;
    }

    private function booleanOrError(int $code, bool $isError): bool|CellError
    {
        return $isError ? new CellError(ErrorCode::lookup($code) ?: '#VALUE!') : $code === 1;
    }
}
