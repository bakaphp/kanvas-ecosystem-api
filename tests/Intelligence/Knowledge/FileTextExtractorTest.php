<?php

declare(strict_types=1);

namespace Tests\Intelligence\Knowledge;

use DateTimeImmutable;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Filesystem\Services\FileTextExtractor;
use Kanvas\Filesystem\Support\Excel\Biff2Reader;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Ods;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Traits\BuildsDocumentFixtures;
use ZipArchive;

class FileTextExtractorTest extends TestCase
{
    use BuildsDocumentFixtures;

    #[DataProvider('supportedExtensions')]
    public function testSupportsIndexableDocumentTypes(string $name, bool $expected): void
    {
        $file = new Filesystem(['name' => $name]);

        $this->assertSame($expected, new FileTextExtractor()->supports($file));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function supportedExtensions(): array
    {
        return [
            'txt' => ['policy.txt', true],
            'md' => ['README.md', true],
            'markdown' => ['guide.markdown', true],
            'log' => ['worker.log', true],
            'pdf' => ['handbook.pdf', true],
            'uppercase pdf' => ['HANDBOOK.PDF', true],
            'csv' => ['employees.csv', true],
            'tsv' => ['export.tsv', true],
            'json' => ['payload.json', true],
            'docx' => ['contract.docx', true],
            'pptx' => ['deck.pptx', true],
            'legacy ppt not supported' => ['deck.ppt', false],
            'xlsx' => ['sheet.xlsx', true],
            'xls' => ['legacy.xls', true],
            'ods' => ['libreoffice.ods', true],
            'image not supported' => ['logo.png', false],
            'zip not supported' => ['bundle.zip', false],
            // Says nothing either way, so the bytes are read to find out — they, not the name, pick the parser.
            'no extension' => ['noext', true],
        ];
    }

    public function testAnExcel2WorkbookIsReadLikeAnyOtherSpreadsheet(): void
    {
        $bytes = self::biff2Bytes(
            [
                ['Code', 'Description', 'Qty', 'Price', 'Due'],
                ['0012', "Caf\xE9 marker", 6, 3.25, [46265.0, 1]],
                ['0013', null, 40000, 0.5, null],
            ],
            ['General', 'yyyy-mm-dd'],
        );
        $extractor = new FileTextExtractor();

        $this->assertSame('xls', $extractor->formatOf($bytes));
        $this->assertSame(
            [[
                'name' => 'Worksheet',
                'rows' => [
                    ['Code', 'Description', 'Qty', 'Price', 'Due'],
                    ['0012', 'Café marker', '6', '3.25', '2026-08-31'],
                    ['0013', null, '40000', '0.5', null],
                ],
                'partial' => false,
            ]],
            $extractor->sheetRows($bytes, 'xls'),
        );
    }

    public function testAnExcel2FormulaReadsAsTheValueItWasSavedWith(): void
    {
        $formula = static fn (int $column, string $result): string => pack('vv', 0x0006, 17)
            . pack('vv', 1, $column) . "\x00\x00\x00" . $result . "\x00\x00";
        $bytes = self::biff2Bytes(
            [['Total', 'Note']],
            records: $formula(0, pack('e', 19.5))
                . $formula(1, "\x00\x00\x00\x00\x00\x00\xFF\xFF")
                . pack('vv', 0x0007, 3) . "\x02ok",
        );

        $this->assertSame("# Sheet: Worksheet\nTotal\tNote\n19.5\tok", new FileTextExtractor()->extractFromBytes($bytes));
    }

    public function testAnExcel2WorkbookKeepsItsOwnCodePageAndDateSystem(): void
    {
        $bytes = self::biff2Bytes(
            [["Caf\x82", [44803.0, 1]]],
            ['General', 'yyyy-mm-dd'],
            pack('vvv', 0x0042, 2, 437) . pack('vvv', 0x0022, 2, 1),
        );

        $this->assertSame("# Sheet: Worksheet\nCafé\t2026-08-31", new FileTextExtractor()->extractFromBytes($bytes));
    }

    public function testAnExcel2ErrorCellKeepsItsRow(): void
    {
        $record = static fn (int $type, int $row, string $value): string => pack('vv', $type, 7 + strlen($value))
            . pack('vv', $row, 0) . "\x00\x00\x00" . $value;
        $bytes = self::biff2Bytes(
            [['Qty']],
            records: $record(0x0005, 1, "\x2A\x01")
                . $record(0x0006, 2, "\x02\x00\x07\x00\x00\x00\xFF\xFF\x00\x00")
                . $record(0x0004, 3, "\x04#N/A"),
        );

        $this->assertSame(
            "# Sheet: Worksheet\nQty\n#N/A\n#DIV/0!\n#N/A",
            new FileTextExtractor()->extractFromBytes($bytes),
        );

        $path = (string) tempnam(sys_get_temp_dir(), 'biff2');
        file_put_contents($path, $bytes);
        $sheet = new Biff2Reader()->load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame(
            [DataType::TYPE_ERROR, DataType::TYPE_ERROR, DataType::TYPE_STRING],
            array_map(fn (string $at): string => $sheet->getCell($at)->getDataType(), ['A2', 'A3', 'A4']),
        );
    }

    #[DataProvider('formatsInThe1904DateSystem')]
    public function testOnlyAnExcel2DateIsMovedFromThe1904DateSystem(string $format, float $value, string $shown): void
    {
        $bytes = self::biff2Bytes([[[$value, 1]]], ['General', $format], pack('vvv', 0x0022, 2, 1));

        $this->assertSame("# Sheet: Worksheet\n" . $shown, new FileTextExtractor()->extractFromBytes($bytes));
    }

    /** @return array<string, array{0: string, 1: float, 2: string}> */
    public static function formatsInThe1904DateSystem(): array
    {
        return [
            'positive number with negative date' => ['0;yyyy-mm-dd', 10.0, '10'],
            'condition chooses a number' => ['[>=100]yyyy-mm-dd;0', 10.0, '10'],
            'condition chooses a date' => ['[<100]0;yyyy-mm-dd', 44803.0, '2026-08-31'],
            'an elapsed time stays' => ['[h]:mm', 0.5, '12:00'],
            'quoted brackets are not an elapsed time' => ['yyyy-mm-dd "[s]"', 44803.0, '2026-08-31 [s]'],
            'another sign may hold the elapsed time' => ['yyyy-mm-dd;[h]:mm', 44803.0, '2026-08-31'],
        ];
    }

    #[DataProvider('brokenExcel2Records')]
    public function testABrokenExcel2RecordReadsAsNothing(string $record): void
    {
        $bytes = self::biff2Bytes([['Code']], records: $record);

        $this->assertSame([], new FileTextExtractor()->sheetRows($bytes, 'xls'));
    }

    /** @return array<string, array{0: string}> */
    public static function brokenExcel2Records(): array
    {
        $at = "\x01\x00\x00\x00\x00\x00\x00";

        return [
            'a flag record without its flag' => [pack('vv', 0x0005, 7) . $at],
            'a text longer than its record' => [pack('vv', 0x0004, 10) . $at . "\x05ab"],
        ];
    }

    public function testACutExcel2WorkbookIsNotReadAsAShorterOne(): void
    {
        $bytes = substr(self::biff2Bytes([['Code', 'Qty'], ['A-1', 6]]), 0, -8);

        $this->assertSame('', new FileTextExtractor()->extractFromBytes($bytes));
        $this->assertSame([], new FileTextExtractor()->sheetRows($bytes, 'xls'));
    }

    /** The tool's error copy names these, so a drift here silently misleads every agent. */
    public function testTheSupportedListIsTheOneTheToolAdvertises(): void
    {
        $this->assertSame(
            [
                'csv', 'docx', 'graphql', 'ini', 'js', 'json', 'jsx', 'log', 'markdown', 'md', 'ndjson',
                'ods', 'pdf', 'php', 'pptx', 'py', 'rb', 'sh', 'sql', 'toml', 'ts', 'tsv', 'tsx', 'txt', 'xls',
                'xlsx', 'xml', 'yaml', 'yml',
            ],
            collect(FileTextExtractor::supportedExtensions())->sort()->values()->all(),
        );
    }

    /**
     * A DOCX is a zip, and a zip member decompresses to an unbounded size — a small upload expands by
     * orders of magnitude and the text pipeline then copies whatever came out several times over.
     * The read itself is bounded, so what lands in memory is the cap, not the member.
     */
    public function testAnOversizeArchiveMemberIsBoundedAtTheRead(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bomb') . '.docx';

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<w:p>' . str_repeat('A', 200_000) . '</w:p>');
        $zip->close();

        $text = new FileTextExtractor(1000)->extractFrom((string) file_get_contents($path), 'docx');
        @unlink($path);

        $this->assertStringContainsString('[truncated]', $text);
        $this->assertLessThan(5000, strlen($text), 'the cap must bound the read, not just the output');
    }

    /** A document under the cap keeps every character and gains no marker. */
    public function testASmallDocumentIsNotTruncated(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'doc') . '.docx';

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<w:p>hello world</w:p>');
        $zip->close();

        $text = new FileTextExtractor()->extractFrom((string) file_get_contents($path), 'docx');
        @unlink($path);

        $this->assertSame('hello world', $text);
    }

    /**
     * The cap has to bite during load(), not while rendering: by render time every row is already
     * built in memory, which is the cost the cap exists to avoid.
     */
    public function testASpreadsheetBeyondTheRowCapIsBoundedAtParse(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();

        for ($row = 1; $row <= 2600; $row++) {
            $sheet->setCellValue('A' . $row, 'row' . $row);
        }

        $path = tempnam(sys_get_temp_dir(), 'sheet') . '.xlsx';
        new Xlsx($book)->save($path);

        $text = new FileTextExtractor()->extractFrom((string) file_get_contents($path), 'xlsx');
        @unlink($path);

        $this->assertStringContainsString('row1', $text);
        $this->assertStringContainsString('row2000', $text);
        $this->assertStringNotContainsString('row2600', $text);
        // The loader stops at the cap, so the rows past it never reach the render; without the note the model
        // reads a cut sheet as a complete one.
        $this->assertStringContainsString('range reaches row 2600; only the first 2000 rows were read', $text);
    }

    public function testASheetWiderThanTheColumnCapIsBoundedAndSaysSo(): void
    {
        $text = $this->extractWorkbook(['Wide' => $this->grid(rows: 3, columns: 150)]);

        $this->assertStringContainsString('r1c100', $text);
        $this->assertStringNotContainsString('r1c101', $text);
        $this->assertStringContainsString('range reaches column ET; only the first 100 columns were read', $text);
    }

    /** The note belongs to the sheet that was cut, not to the whole workbook. */
    public function testOnlyTheCutSheetCarriesTheNote(): void
    {
        $text = $this->extractWorkbook([
            'Narrow' => $this->grid(rows: 2, columns: 3),
            'Wide' => $this->grid(rows: 2, columns: 150),
        ]);

        [$narrow, $wide] = explode('# Sheet: Wide', $text);

        $this->assertStringNotContainsString('only the first', $narrow);
        $this->assertStringContainsString('only the first 100 columns were read', $wide);
    }

    public function testAPictureInACellIsAnEmptyCell(): void
    {
        $png = (string) tempnam(sys_get_temp_dir(), 'pic');
        file_put_contents($png, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        ));
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->fromArray([['Code', 'Image', 'Qty'], ['A-1', null, 6], ['A-2', null, 12]]);

        foreach (['B2', 'B3'] as $cell) {
            $picture = new Drawing();
            $picture->setPath($png);
            $sheet->setCellValue($cell, $picture);
        }

        $bytes = $this->xlsxBytes($book);
        @unlink($png);
        $extractor = new FileTextExtractor();
        $read = $extractor->sheetRows($bytes, 'xlsx')[0];

        $this->assertFalse($read['partial']);
        $this->assertSame([['Code', 'Image', 'Qty'], ['A-1', null, '6'], ['A-2', null, '12']], $read['rows']);
        $this->assertStringContainsString("A-2\t\t12", $extractor->extractFrom($bytes, 'xlsx'));
    }

    public function testASheetInsideTheCapsCarriesNoNote(): void
    {
        $this->assertStringNotContainsString(
            'only the first',
            $this->extractWorkbook(['Small' => $this->grid(rows: 5, columns: 5)]),
        );
    }

    /**
     * The reader also asks the filter about column widths and row heights, never showing it a cell's
     * value — so a width set far past the data must not read as columns the model is missing.
     */
    public function testFormattingPastTheDataIsNotReportedAsMissingColumns(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Narrow');
        $sheet->fromArray([['a', 'b', 'c'], ['1', '2', '3']]);
        $sheet->getColumnDimension('EZ')->setWidth(20);

        $text = $this->extractBook($book);

        $this->assertStringContainsString("a\tb\tc", $text);
        $this->assertStringNotContainsString('columns were read', $text);
    }

    /**
     * The render shows the workbook's first 2000 rows across all sheets, so loading more than that is memory
     * spent on nothing; capping each sheet on its own let many large sheets multiply the cost.
     */
    public function testTheRowBudgetIsSharedAcrossSheetsInOrder(): void
    {
        $text = $this->extractWorkbook([
            'One' => $this->grid(rows: 1500, columns: 2),
            'Two' => $this->grid(rows: 1500, columns: 2),
            'Three' => $this->grid(rows: 1500, columns: 2),
        ]);

        [, $one, $two, $three] = preg_split('/# Sheet: \w+/', $text);

        $this->assertStringContainsString('r1500c1', $one);
        $this->assertStringNotContainsString('only the first', $one);
        $this->assertStringContainsString('r500c1', $two);
        $this->assertStringNotContainsString('r501c1', $two);
        $this->assertStringContainsString('only the first 500 rows were read', $two);
        $this->assertStringNotContainsString('r1c1', $three);
        $this->assertStringContainsString('not read: the 2000-row budget', $three);
    }

    /**
     * @param array<string, list<list<string>>> $sheets
     */
    private function extractWorkbook(array $sheets): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach ($sheets as $title => $rows) {
            $book->createSheet()->setTitle($title)->fromArray($rows);
        }

        return $this->extractBook($book);
    }

    private function extractBook(Spreadsheet $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet') . '.xlsx';
        new Xlsx($book)->save($path);

        $text = new FileTextExtractor()->extractFrom((string) file_get_contents($path), 'xlsx');
        @unlink($path);

        return $text;
    }

    /**
     * @return list<list<string>>
     */
    private function grid(int $rows, int $columns): array
    {
        $grid = [];

        for ($row = 1; $row <= $rows; $row++) {
            $line = [];

            for ($column = 1; $column <= $columns; $column++) {
                $line[] = "r{$row}c{$column}";
            }

            $grid[] = $line;
        }

        return $grid;
    }

    public function testAnUnsupportedFileIsASkipNotAFailure(): void
    {
        $file = new Filesystem(['name' => 'logo.png', 'url' => 'https://example.invalid/logo.png']);

        // No fetch is attempted — the extension is rejected before the URL is touched, which is why
        // an unreachable host here does not throw.
        $this->assertSame('', new FileTextExtractor()->extract($file));
    }

    public function testCsvIsReturnedAsIsBecauseThatIsAlreadyItsReadableForm(): void
    {
        $csv = "name,dept\nAda,Engineering\nGrace,Engineering";

        $this->assertSame($csv, new FileTextExtractor()->extractFrom($csv, 'csv'));
    }

    public function testAByteOrderMarkIsStrippedSoTheFirstHeaderIsNotCorrupted(): void
    {
        $text = new FileTextExtractor()->extractFrom("\xEF\xBB\xBFname,dept\nAda,Engineering", 'csv');

        $this->assertStringStartsWith('name,dept', $text);
    }

    public function testMinifiedJsonComesBackReadable(): void
    {
        $text = new FileTextExtractor()->extractFrom('{"a":1,"b":[2,3]}', 'json');

        $this->assertStringContainsString("\n", $text);
        $this->assertSame(['a' => 1, 'b' => [2, 3]], json_decode($text, true));
    }

    /** Invalid JSON is still content worth handing over — refusing it would lose the whole file. */
    public function testInvalidJsonIsReturnedRaw(): void
    {
        $this->assertSame('{not json', new FileTextExtractor()->extractFrom('{not json', 'json'));
    }

    public function testAnExcelSheetIsRenderedAsTabSeparatedRowsUnderItsSheetName(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Employees');
        $sheet->fromArray([['name', 'dept'], ['Ada', 'Engineering']], null, 'A1');

        $path = tempnam(sys_get_temp_dir(), 'xlsxtest') . '.xlsx';
        new Xlsx($book)->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        $text = new FileTextExtractor()->extractFrom($bytes, 'xlsx');

        $this->assertStringContainsString('# Sheet: Employees', $text);
        $this->assertStringContainsString("name\tdept", $text);
        $this->assertStringContainsString("Ada\tEngineering", $text);
    }

    public function testAnOpenDocumentSpreadsheetIsRenderedAsTabSeparatedRows(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Inventory');
        $sheet->fromArray([['sku', 'price'], ['VIN123', 42000]], null, 'A1');

        $path = tempnam(sys_get_temp_dir(), 'odstest') . '.ods';
        new Ods($book)->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        $text = new FileTextExtractor()->extractFrom($bytes, 'ods');

        $this->assertStringContainsString('# Sheet: Inventory', $text);
        $this->assertStringContainsString("sku\tprice", $text);
        $this->assertStringContainsString("VIN123\t42000", $text);
    }

    /**
     * Paragraph and tab breaks must survive tag-stripping, or a table collapses into one unbroken
     * string that no model can read as rows.
     */
    public function testDocxParagraphsAndTabsBecomeWhitespace(): void
    {
        $xml = '<w:document><w:body>'
            . '<w:p><w:r><w:t>First line</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Ada</w:t></w:r><w:tab/><w:r><w:t>Engineering</w:t></w:r></w:p>'
            . '</w:body></w:document>';

        $path = tempnam(sys_get_temp_dir(), 'docxtest') . '.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        $text = new FileTextExtractor()->extractFrom($bytes, 'docx');

        $this->assertStringContainsString("First line\n", $text);
        $this->assertStringContainsString("Ada\tEngineering", $text);
    }

    /** A corrupt upload is a skip, never an exception into the agent turn. */
    /**
     * The parser comes from the bytes, never a name: the uploader chooses the name, and letting it choose
     * the parser lets crafted bytes be routed into whichever decoder they target.
     */
    public function testEachFormatIsReadByItsOwnParserFromItsBytesAlone(): void
    {
        $extractor = new FileTextExtractor();

        $this->assertStringContainsString("sku\tqty", $extractor->extractFromBytes($this->spreadsheetBytes('Xlsx')));
        $this->assertStringContainsString("sku\tqty", $extractor->extractFromBytes($this->spreadsheetBytes('Xls')));
        $this->assertStringContainsString('"a": 1', $extractor->extractFromBytes('{"a":1}'));
        $this->assertSame("name,dept\nAda,Engineering", $extractor->extractFromBytes("name,dept\nAda,Engineering"));
    }

    /**
     * libmagic calls this file plain application/zip, so trusting it alone would refuse every such ODS; the
     * archive's contents are what identify it.
     */
    public function testAnOdsLibmagicCannotNameIsStillRead(): void
    {
        $bytes = $this->spreadsheetBytes('Ods');

        $this->assertSame('application/zip', FilesystemServices::detectMimeTypeFromBytes($bytes));
        $this->assertStringContainsString("sku\tqty", new FileTextExtractor()->extractFromBytes($bytes));
    }

    public function testAWordDocumentIsReadFromItsBytes(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'doc') . '.docx';

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<w:p>quarterly revenue</w:p>');
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->close();

        $bytes = (string) file_get_contents($path);
        @unlink($path);

        $this->assertSame('quarterly revenue', new FileTextExtractor()->extractFromBytes($bytes));
    }

    public function testAPresentationIsReadInTheOrderTheDeckShowsIt(): void
    {
        $text = new FileTextExtractor()->extractFromBytes($this->pptxBytes([
            2 => ['Agenda'],
            1 => ['Revenue', 'Q3 up 12%'],
        ]));

        $this->assertSame("# Slide 1\nAgenda\n# Slide 2\nRevenue\nQ3 up 12%", $text);
    }

    public function testWithoutASlideListTheFilesAreReadInNumberNotZipOrder(): void
    {
        $text = new FileTextExtractor()->extractFromBytes($this->pptxBytes(
            [10 => ['Closing'], 2 => ['Revenue'], 1 => ['Agenda']],
            listed: false
        ));

        $this->assertSame("# Slide 1\nAgenda\n# Slide 2\nRevenue\n# Slide 3\nClosing", $text);
    }

    public function testADeckPastTheByteBudgetIsCutAndSaysSo(): void
    {
        $text = new FileTextExtractor(maxArchiveMemberBytes: 200)->extractFromBytes($this->pptxBytes([
            1 => [str_repeat('a', 300)],
            2 => ['never read'],
        ]));

        $this->assertStringEndsWith('… [truncated]', $text);
        $this->assertStringNotContainsString('never read', $text);
    }

    public function testALastSlidePastTheBudgetStillSaysItWasCut(): void
    {
        $text = new FileTextExtractor(maxArchiveMemberBytes: 200)->extractFromBytes($this->pptxBytes([
            1 => [str_repeat('a', 300)],
        ]));

        $this->assertStringEndsWith('… [truncated]', $text);
    }

    public function testADamagedPdfIsASkipNotAThrow(): void
    {
        $this->assertSame('', new FileTextExtractor()->extractFromBytes('%PDF-1.4 truncated before any xref'));
    }

    public function testAPdfIsReadFromItsBytes(): void
    {
        $this->assertStringContainsString(
            'Contrato de servicio',
            new FileTextExtractor()->extractFromBytes($this->pdfBytes('Contrato de servicio'))
        );
    }

    /** Bytes no parser here recognises are refused, not dumped into a prompt as garbage text. */
    public function testUnrecognisedBinaryIsRefused(): void
    {
        $this->assertSame('', new FileTextExtractor()->extractFromBytes(random_bytes(512) . "\x00\x01\x02"));
    }

    private function spreadsheetBytes(string $writer): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([['sku', 'qty'], ['PIM-001', '42']]);

        $path = tempnam(sys_get_temp_dir(), 'book');
        IOFactory::createWriter($book, $writer)->save($path);

        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    public function testCorruptBinaryIsASkipNotAThrow(): void
    {
        $extractor = new FileTextExtractor();

        $this->assertSame('', $extractor->extractFrom('not a pdf at all', 'pdf'));
        $this->assertSame('', $extractor->extractFrom('not a zip at all', 'docx'));
        $this->assertSame('', $extractor->extractFrom('not a workbook', 'xlsx'));
    }

    /**
     * A date cell holds a serial number; only the display format makes it a date. Reading raw handed
     * the model 46265 instead of 2026-08-31 — plausible-looking noise it would then reason from.
     */
    public function testDatesAndCurrencyComeBackAsTheSheetDisplaysThem(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('A1', 'hired');
        $sheet->setCellValue('B1', 'salary');
        $sheet->setCellValue('A2', Date::PHPToExcel(new DateTimeImmutable('2026-08-31')));
        $sheet->getStyle('A2')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_YYYYMMDD);
        $sheet->setCellValue('B2', 45000);
        $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('$#,##0.00');

        $text = new FileTextExtractor()->extractFrom($this->xlsxBytes($book), 'xlsx');

        $this->assertStringContainsString('2026-08-31', $text);
        $this->assertStringNotContainsString('46265', $text);
        $this->assertStringContainsString('$45,000.00', $text);
    }

    public function testDataPastABlankStretchAtTheRowLimitMarksTheSheetPartial(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setCellValue('A1', 'sku');
        $book->getActiveSheet()->setCellValue('A2050', 'WIDGET-9');

        $sheets = new FileTextExtractor()->sheetRows($this->xlsxBytes($book), 'xlsx');

        $this->assertTrue($sheets[0]['partial']);
    }

    public function testFormattingPastTheRowLimitDoesNotMarkTheSheetPartial(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setCellValue('A1', 'sku');
        $book->getActiveSheet()->getStyle('A2050')->getFont()->setBold(true);

        $sheets = new FileTextExtractor()->sheetRows($this->xlsxBytes($book), 'xlsx');

        $this->assertFalse($sheets[0]['partial']);
    }

    private function xlsxBytes(Spreadsheet $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsxtest') . '.xlsx';
        new Xlsx($book)->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /**
     * read_file hands this text back as a tool result, which is JSON like everything else sent to a
     * provider: a Windows-1252 export returned byte for byte fails the turn it was read in.
     */
    public function testAWindows1252ExportIsReturnedAsUtf8(): void
    {
        $csv = "Persona;\xC1rea\nJENNIFER NU\xD1EZ;Direcci\xF3n\n";

        $text = new FileTextExtractor()->extractFromBytes($csv);

        $this->assertNotFalse(json_encode($text));
        $this->assertStringContainsString('JENNIFER NUÑEZ;Dirección', $text);
    }
}
