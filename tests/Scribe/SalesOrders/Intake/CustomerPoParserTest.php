<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\FilesystemMapper;
use Kanvas\Filesystem\Services\FileTextExtractor;
use Kanvas\Intelligence\Agents\Enums\AgentLlmProviderEnum;
use Kanvas\Intelligence\Agents\Models\AgentLlmConfig;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoColumnMapAgent;
use Kanvas\Scribe\SalesOrders\Intake\Agents\CustomerPoDocumentAgent;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPo;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoParseStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoParser;
use Kanvas\Users\Models\Users;
use Laravel\Ai\AiManager;
use Laravel\Ai\Enums\Lab;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\TestCase;
use Tests\Traits\BuildsDocumentFixtures;

/**
 * The sample files keep the layout of real customer POs, with made-up prices: PO 3848 (pack-unit labels,
 * customer codes), and excerpts of T1015 (HTML entities, a row without SKU, a grand total) and T1002 (every
 * quantity a broken `#VALUE!` formula).
 */
class CustomerPoParserTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsDocumentFixtures;
    use HasThrowawayCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence'];

    private const array PO_3848_MAP = [
        'upc' => 'UPC',
        'customer_code' => 'MFR ID',
        'description' => 'Product',
        'quantity' => 'Qty',
        'quantity_unit' => 'Qty Label',
        'unit_price' => 'Unit Cost',
    ];

    private const array T1015_MAP = [
        'upc' => 'UPC',
        'sku' => 'SKU',
        'customer_code' => 'SSI SKU',
        'description' => 'Name',
        'quantity' => 'Qty',
        'unit_price' => 'Price',
        'line_total' => 'Total',
    ];

    private const array SHEET_MAP = ['upc' => 'UPC', 'sku' => 'SKU', 'quantity' => 'QTY'];

    private const string FIRST_SHEET = "UPC,SKU,QTY\n4511338002483,WIDGET-1,3\n4511338002490,WIDGET-2,24";

    private const string ONE_CELL_TITLES = <<<'CSV'
Suppl #:,,P.O. #:,,10001,,Page:,1 of 1
,QTY  ITEM NUMBER  DESCRIPTION  COST  EXT COST
3,,4511338002483,,WIDGET ONE,,2.89,8.67
6,,4511338002506,,WIDGET TWO,,3.14,18.84
CSV;

    private Companies $seller;
    private Users $user;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var Users $user */
        $user = auth()->user();
        $this->user = $user;
        $this->seller = $this->freshCompany();
    }

    public function testReadsPo3848AndRemembersItsLayout(): void
    {
        $this->fakeColumnMap(self::PO_3848_MAP);

        $po = $this->parser()->parseBytes($this->fixture('po-3848.csv'));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertCount(60, $po->lines);
        $this->assertSame('CMI6SEA', $po->lines[0]->customerCode);
        $this->assertSame('4511338053645', $po->lines[0]->upc);
        $this->assertSame(13.0, $po->lines[0]->unitPrice);

        $orange = $this->lineWithCode($po->lines, 'CMYR68-S');
        $this->assertSame(1.0, $orange->quantity);
        $this->assertSame(3, $orange->unitsStatedInLabel());
        $this->assertSame(6, $this->lineWithCode($po->lines, 'CM0-S')->unitsStatedInLabel());
        $this->assertNotNull($po->layoutId);

        CustomerPoColumnMapAgent::fake(fn () => $this->fail('A known layout must not ask the model again.'));
        CustomerPoDocumentAgent::fake(fn () => $this->fail('No preamble and no email: nothing for the model to read.'));

        $again = $this->parser()->parseBytes($this->fixture('po-3848.csv'));

        $this->assertTrue($again->isParsed());
        $this->assertSame($po->layoutId, $again->layoutId);
    }

    public function testReadsT1015WithEntitiesMissingSkusAndATotalRow(): void
    {
        $this->fakeColumnMap(self::T1015_MAP, skip: ['GRAND TOTAL']);

        $po = $this->parser()->parseBytes($this->fixture('t1015-excerpt.csv'));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertCount(8, $po->lines);
        $this->assertSame("Copic - Sketch Marker - Robin's Egg Blue - B02", $po->lines[2]->description);
        $this->assertSame('Copic - Sketch & Ciao - Medium Broad Nibs', $po->lines[3]->description);
        $this->assertNull($po->lines[4]->sku);
        $this->assertSame('I6PORTRAIT', $po->lines[4]->customerCode);
        $this->assertSame(42.0, $po->lines[0]->quantity);
        $this->assertSame(130.20, $po->lines[0]->lineTotal);
    }

    public function testT1002WithFormulaErrorsIsUnreadable(): void
    {
        $this->fakeColumnMap(
            ['upc' => 'UPC', 'sku' => 'SKU', 'description' => 'Name', 'quantity' => 'Qty', 'unit_price' => 'Price', 'line_total' => 'Total'],
        );

        $po = $this->parser()->parseBytes($this->fixture('t1002-excerpt.csv'));

        $this->assertSame(CustomerPoParseStatusEnum::UNREADABLE, $po->status);
        $this->assertStringContainsString('#VALUE!', $po->warnings[0]);
    }

    public function testAMapThatFailsTheDataChecksIsDoubtfulAndNotSaved(): void
    {
        $this->fakeColumnMap([...self::T1015_MAP, 'quantity' => 'Total']);
        StructuredRead::fake([['lines' => []]]);

        $po = $this->parser()->parseBytes($this->fixture('t1015-excerpt.csv'));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertNull($po->layoutId);
        $this->assertFalse($this->layoutSaved());
    }

    public function testAPersonCorrectionIsUsedAndSavedAsConfirmed(): void
    {
        CustomerPoColumnMapAgent::fake(fn () => $this->fail('A correction needs no model call for the map.'));

        $po = $this->parser()->parseBytes($this->fixture('t1015-excerpt.csv'), columnMap: self::T1015_MAP);

        $this->assertTrue($po->isParsed());
        $layout = FilesystemMapper::query()->where('id', $po->layoutId)->firstOrFail();
        $this->assertSame($this->user->getId(), $layout->configuration['confirmed_by_users_id']);
    }

    public function testALayoutSavedByOlderInstructionsIsReadAgainUnlessAPersonConfirmedIt(): void
    {
        $this->fakeColumnMap(self::T1015_MAP, skip: ['GRAND TOTAL']);
        $file = $this->fixture('t1015-excerpt.csv');
        $layout = FilesystemMapper::query()
            ->where('id', $this->parser()->parseBytes($file)->layoutId)
            ->firstOrFail();
        $older = [...$layout->configuration, 'version' => null];
        $layout->configuration = $older;
        $layout->saveOrFail();

        $asked = 0;
        CustomerPoColumnMapAgent::fake(function () use (&$asked): array {
            $asked++;

            return ['mapping' => self::T1015_MAP, 'skip_row_patterns' => ['GRAND TOTAL']];
        });

        $this->assertSame($layout->getId(), $this->parser()->parseBytes($file)->layoutId);
        $this->assertSame(1, $asked);

        $layout->refresh();
        $layout->configuration = [...$older, 'confirmed_by_users_id' => $this->user->getId()];
        $layout->saveOrFail();
        $this->parser()->parseBytes($file);

        $this->assertSame(1, $asked);
    }

    public function testAPagedReportOrdersOnlyItsProducts(): void
    {
        $this->fakeColumnMap([
            'upc' => 'Reorder #',
            'description' => 'Description',
            'quantity' => 'Quantity',
            'unit_price' => 'Cost US',
        ]);

        $po = $this->parser()->parseBytes(<<<'CSV'
Reorder #,Description,Quantity,Cost US
4511338002575,MARKER 1PC,3,3.14
,B14 LIGHT BLUE,,
4511338002858,MARKER 1PC,3,3.14
08/19/2026 4:55 PM,,,
PURCHASE ORDER - OPEN,,,
,,CHEAPEST,
Reorder #,Description,Quantity,Cost US
,E00 COTTON PEARL,,
4511338002964,MARKER 1PC,,3.14
4511338003251,MARKER 1PC,3,3.14
MARKERSET,,,3.14
,,9,
CSV);

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame([3.0, 3.0, null, 3.0, null], array_column($po->lines, 'quantity'));
        $this->assertSame('MARKER 1PC B14 LIGHT BLUE', $po->lines[0]->description);
        $this->assertSame('MARKER 1PC E00 COTTON PEARL', $po->lines[1]->description);
    }

    public function testARowOfWordsStaysItsOwnLineWhenNoColumnHoldsCodes(): void
    {
        $this->fakeColumnMap(['description' => 'Description', 'quantity' => 'Quantity']);

        $po = $this->parser()->parseBytes(<<<'CSV'
Description,Quantity,Notes
RED MARKER,3,
BLUE MARKER,,
Description,Quantity,Notes
GREEN MARKER,2,
CSV);

        $this->assertContains('BLUE MARKER', array_column($po->lines, 'description'));
        $this->assertContains('RED MARKER', array_column($po->lines, 'description'));
    }

    public function testReadsAnExcelFileWithTheSameLayout(): void
    {
        $this->fakeColumnMap(self::T1015_MAP, skip: ['GRAND TOTAL']);

        $po = $this->parser()->parseBytes($this->xlsxFrom($this->fixture('t1015-excerpt.csv')));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame('xlsx', $po->format);
        $this->assertSame('4511338002483', $po->lines[0]->upc);
        $this->assertSame(42.0, $po->lines[0]->quantity);
    }

    public function testReadsAnExcelFileWhoseHeaderIsSplitOverTwoRows(): void
    {
        $this->fakeColumnMap([
            'upc' => 'UPC',
            'sku' => 'MFG PART #',
            'description' => 'DESCRIPTION',
            'quantity' => 'ORDER QTY',
            'unit_price' => 'COST',
        ]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(<<<'CSV'
BUYER PURCHASE ORDER
VENDOR:,,,SHIP TO:
ARTCO,,,STORE ONE

PURCHASE ORDER,,,10001
DATE,,,JUNE 1 2026

BUYER SKU,,UPC,DESCRIPTION,ORDER
,MFG PART #,,,QTY,COST,UNITS,EXTENDED,FINAL QTY,NOTES
AB-1,AB-1,4511338002483,WIDGET ONE,3,2.89,EA,8.67,3,
AB-2,AB-2,4511338002506,WIDGET TWO,6,3.14,EA,18.84,6,
AB-3,AB-3,4511338053645,WIDGET THREE,12,1.57,EA,18.84,12,
CSV));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertCount(3, $po->lines);
        $this->assertSame('4511338002483', $po->lines[0]->upc);
        $this->assertSame(3.0, $po->lines[0]->quantity);
        $this->assertSame(1.57, $po->lines[2]->unitPrice);
    }

    public function testReadsThePoFromALaterSheetWhenTheFirstIsACover(): void
    {
        CustomerPoColumnMapAgent::fake([
            ['mapping' => [], 'skip_row_patterns' => []],
            ['mapping' => self::SHEET_MAP, 'skip_row_patterns' => []],
        ]);

        $po = $this->parser()->parseBytes($this->xlsxFrom('Please ship as soon as possible', self::FIRST_SHEET));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-1', 'WIDGET-2'], array_column($po->lines, 'sku'));
        $this->assertContains('The lines were read from sheet "Sheet2".', $po->warnings);
    }

    public function testThePoNumberOnTheCoverSheetIsKept(): void
    {
        $prompts = [];
        CustomerPoColumnMapAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return count($prompts) === 1
                ? ['mapping' => [], 'skip_row_patterns' => []]
                : ['mapping' => self::SHEET_MAP, 'skip_row_patterns' => [], 'po_number' => '3848'];
        });

        $po = $this->parser()->parseBytes($this->xlsxFrom("PO number 3848\nShip,To,Somewhere", self::FIRST_SHEET));

        $this->assertSame('3848', $po->poNumber);
        $this->assertStringContainsString('PO number 3848', $prompts[1]);
    }

    public function testAFormLikeCoverSheetRaisesNoDoubt(): void
    {
        CustomerPoColumnMapAgent::fake([
            ['mapping' => [], 'skip_row_patterns' => []],
            ['mapping' => self::SHEET_MAP, 'skip_row_patterns' => []],
        ]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO Number,3848,Date,12/20/2026\nShip to,Store 12,Terms,Net 30\nBuyer,Ann\n"
                . "Contact,Role,Email\nAnn,Buyer,ann2@example.test",
            self::FIRST_SHEET
        ));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertFalse($po->needsReadingCheck);
        $this->assertSame(['WIDGET-1', 'WIDGET-2'], array_column($po->lines, 'sku'));
    }

    public function testAPoNumberFarDownTheCoverSheetIsKept(): void
    {
        $prompts = [];
        CustomerPoColumnMapAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return count($prompts) === 1
                ? ['mapping' => [], 'skip_row_patterns' => []]
                : ['mapping' => self::SHEET_MAP, 'skip_row_patterns' => []];
        });

        $this->parser()->parseBytes($this->xlsxFrom(
            'Ship,To,Somewhere' . str_repeat("\nPlease read the terms", 30) . "\nPO number 3848",
            self::FIRST_SHEET
        ));

        $this->assertStringContainsString('PO number 3848', $prompts[1]);
    }

    #[TestWith(["Item,Units,Note\nA-1,2,x"])]
    #[TestWith(["Item,Units,Note\nA-1,2,"])]
    #[TestWith(["Item,Units,Note\nA-1,#VALUE!,x"])]
    #[TestWith(["Item,Units,Note\nWidget,TBD,"])]
    #[TestWith(["Style,8,9,10\nPolo shirt,2,3,1"])]
    #[TestWith(["A-1,Widget,2\nA-2,Gadget,3"])]
    public function testATableThatCannotBeReadIsNotSkippedForALaterSheet(string $table): void
    {
        CustomerPoColumnMapAgent::fake([
            ['mapping' => [], 'skip_row_patterns' => []],
            ['mapping' => self::SHEET_MAP, 'skip_row_patterns' => []],
        ]);

        $po = $this->parser()->parseBytes($this->xlsxFrom($table, self::FIRST_SHEET));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertContains('Sheet "Sheet1" also looks like a table and could not be read.', $po->warnings);
    }

    public function testAWorkbookPastTheRowBudgetWaitsForAPerson(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);
        $rows = implode("\n", array_map(fn (int $row): string => "4511338002506,FILLER-{$row},1", range(1, 2100)));

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::FIRST_SHEET . "\n" . $rows));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertContains('Sheet "Sheet1" could not be read completely.', $po->warnings);
    }

    public function testTheSameFooterOnTwoSheetsIsNotARepeatedProduct(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP, skip: ['SUBTOTAL']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            self::FIRST_SHEET . "\n,SUBTOTAL,",
            "UPC,SKU,QTY\n4511338002506,WIDGET-3,6\n,SUBTOTAL,"
        ));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-1', 'WIDGET-2', 'WIDGET-3'], array_column($po->lines, 'sku'));
    }

    public function testAnExactCopyOfASheetIsReadOnceByTheWholeReading(): void
    {
        CustomerPoColumnMapAgent::fake(fn (): array => ['mapping' => [], 'skip_row_patterns' => []]);
        $prompts = [];
        StructuredRead::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return $this->reading(total: 27.51);
        });

        $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES, self::ONE_CELL_TITLES));

        $this->assertSame(1, substr_count(implode("\n", $prompts), 'WIDGET ONE'));
    }

    public function testADoubtBetweenSheetsStillMakesTheOrderForAPersonToCheck(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            self::FIRST_SHEET,
            "UPC,SKU,QTY\n4511338002483,WIDGET-1,5"
        ));

        $this->assertTrue($po->needsReadingCheck);
        $this->assertSame(['WIDGET-1', 'WIDGET-2'], array_column($po->lines, 'sku'));
    }

    public function testAZeroItemCodeStillCountsAsARepeat(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom("UPC,SKU,QTY\n,0,2", "UPC,SKU,QTY\n,0,5"));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status, implode(' ', $po->warnings));
    }

    public function testALaterSheetWithTheSameColumnsContinuesThePo(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            self::FIRST_SHEET,
            "Upc,Sku,Qty\n4511338002506,WIDGET-3,6"
        ));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-1', 'WIDGET-2', 'WIDGET-3'], array_column($po->lines, 'sku'));
        $this->assertSame([1, 2, 3], array_column($po->lines, 'position'));
    }

    public function testACopyOfTheSheetIsNotOrderedTwice(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::FIRST_SHEET, self::FIRST_SHEET));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertCount(2, $po->lines);
    }

    public function testASheetThatRepeatsSomeProductsWaitsForAPerson(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            self::FIRST_SHEET,
            "UPC,SKU,QTY\n4511338002483,WIDGET-1,9"
        ));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertCount(2, $po->lines);
        $this->assertContains(
            'Sheet "Sheet2" repeats products of the PO, so none of its lines were read: check whether it is a copy.',
            $po->warnings
        );
    }

    public function testALaterSheetWithNoQuantitiesDoesNotMakeThePoUnreadable(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            self::FIRST_SHEET,
            "UPC,SKU,QTY\n4511338002506,WIDGET-3,\n,WIDGET-4,\n,WIDGET-5,"
        ));

        $this->assertTrue($po->needsReadingCheck, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-1', 'WIDGET-2'], array_column($po->lines, 'sku'));
        $this->assertContains(
            'Sheet "Sheet2" has products with no quantity, so its lines were left out.',
            $po->warnings
        );
    }

    public function testOnlyTheFilledRowsOfAnOrderFormAreTheOrder(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes(
            "UPC,SKU,QTY\n,WIDGET-1,\n,WIDGET-2,3\n,WIDGET-3,0\n,WIDGET-4,\n,WIDGET-5,#VALUE!\n"
            . ",WIDGET-6,+0\n,WIDGET-7,24\n,WIDGET-8,-0"
        );

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-2', 'WIDGET-5', 'WIDGET-7'], array_column($po->lines, 'sku'));
        $this->assertSame([1, 2, 3], array_column($po->lines, 'position'));
        $this->assertFalse($po->lines[1]->readable, 'A broken formula is a quantity asked for, not an empty row.');
        $this->assertContains('5 rows with no quantity were left out, as on an order form.', $po->warnings);
    }

    public function testADivisionByZeroIsNotAnEmptyRow(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);
        StructuredRead::fake([['lines' => []]]);

        $po = $this->parser()->parseBytes("UPC,SKU,QTY\n,WIDGET-1,3\n,WIDGET-2,#DIV/0!\n,WIDGET-3,#DIV/0!");

        $this->assertSame(CustomerPoParseStatusEnum::UNREADABLE, $po->status);
        $this->assertCount(3, $po->lines);
    }

    public function testAZeroInAccountingFormatIsAnEmptyRowOfAnOrderForm(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(
            [['UPC', 'SKU', 'QTY'], [null, 'WIDGET-1', 0], [null, 'WIDGET-2', 3], [null, 'WIDGET-3', 0]],
            strictNullComparison: true
        );
        $sheet->getStyle('C2:C4')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_ACCOUNTING_USD);

        $po = $this->parser()->parseBytes($this->bytesOf($book));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-2'], array_column($po->lines, 'sku'));
    }

    public function testAFewEmptyQuantitiesStayOnThePoForAPerson(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes("UPC,SKU,QTY\n,WIDGET-1,3\n,WIDGET-2,24\n,WIDGET-3,");

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertCount(3, $po->lines);
        $this->assertFalse($po->lines[2]->readable);
    }

    public function testEachPoOfAFormIsJudgedOnItsOwnRows(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes(
            "PO#,UPC,Qty\n100,4511338002490,4\n100,4511338002483,\n100,4511338002506,\n101,4511338008225,"
        );

        $this->assertSame([4.0], array_column($po->lines, 'quantity'));
        $this->assertContains('2 rows of PO 100 with no quantity were left out, as on an order form.', $po->warnings);
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame(CustomerPoParseStatusEnum::UNREADABLE, $po->others[0]->status);
    }

    public function testALineAboveTheFirstPoNumberStaysOnItWhenEveryNumberedRowIsEmpty(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes(
            "PO#,UPC,Qty\n,4511338002490,4\n100,4511338002483,\n,4511338002506,\n101,4511338008225,6"
        );

        $this->assertSame('100', $po->poNumber);
        $this->assertSame([4.0], array_column($po->lines, 'quantity'));
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame([6.0], array_column($po->others[0]->lines, 'quantity'));
    }

    public function testADoubtfulOrderFormStillSaysHowManyRowsWereLeftOut(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);
        StructuredRead::fake([['lines' => []]]);

        $po = $this->parser()->parseBytes("UPC,SKU,QTY\n123,WIDGET-1,3\n456,WIDGET-2,\n789,WIDGET-3,");

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertContains('2 rows with no quantity were left out, as on an order form.', $po->warnings);
    }

    public function testASheetWithOtherColumnsIsLeftOutAndSaidSo(): void
    {
        $this->fakeColumnMap(self::SHEET_MAP);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::FIRST_SHEET, "Store,Address\n12,Main Street"));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertCount(2, $po->lines);
        $this->assertContains('Sheet "Sheet2" was not read: it does not have the same columns.', $po->warnings);
    }

    public function testASkipPatternNeverDropsARowThatHasAnItemCodeAndAQuantity(): void
    {
        $csv = <<<'CSV'
        UPC,SKU,DESCRIPTION,QTY,COST,NOTES
        4511338002483,WIDGET-1,WIDGET ONE,3,2.89,
        4511338002490,WIDGET-2,WIDGET TWO,24,3.14,0 Available
        4511338002506,WIDGET-3,WIDGET THREE,6,1.57,Discontinued
        ,,ORDER TOTAL,33,,Available in full
        CSV;
        $this->fakeColumnMap(
            ['upc' => 'UPC', 'sku' => 'SKU', 'description' => 'DESCRIPTION', 'quantity' => 'QTY', 'unit_price' => 'COST'],
            skip: ['0 Available', 'Available in full', 'ORDER TOTAL']
        );

        $po = $this->parser()->parseBytes($csv);

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame(['WIDGET-1', 'WIDGET-2', 'WIDGET-3'], array_map(fn ($line) => $line->sku, $po->lines));
        $this->assertSame(24.0, $po->lines[1]->quantity);
    }

    public function testReadsAPoTypedInAnEmail(): void
    {
        CustomerPoDocumentAgent::fake([[
            'po_number' => '3848',
            'po_date' => '2026-10-29',
            'buyer_name' => 'Art Supply Depo Sylvania',
            'buyer_email' => 'orders@artsupplydepo.test',
            'notes' => 'PLEASE CANCEL ALL BACKORDERS - IAMART MEMBER',
            'lines' => [
                [
                    'customer_code' => 'CM0-S',
                    'description' => 'COPIC SKETCH MARKER - 0 - COLORLESS BLENDER',
                    'quantity' => 2,
                    'quantity_unit' => 'boxes - 6 items',
                    'unit_price' => 3.50,
                    'line_total' => 21.00,
                ],
                ['customer_code' => 'CMRATE', 'description' => 'A line with no quantity'],
            ],
        ]]);

        $po = $this->parser()->parseText("PO # 3848\n2 boxes - 6 items CM0-S COPIC SKETCH MARKER 3.50 21.00");

        $this->assertTrue($po->isParsed());
        $this->assertSame('3848', $po->poNumber);
        $this->assertSame('orders@artsupplydepo.test', $po->buyerEmail);
        $this->assertCount(2, $po->lines);
        $this->assertSame(6, $po->lines[0]->unitsStatedInLabel());
        $this->assertFalse($po->lines[1]->readable);
    }

    public function testReadsWhatTheInboxClassifierExtractedFromAPdf(): void
    {
        $po = $this->parser()->parseExtraction([
            'customer_name' => 'The Art Supply Depo',
            'customer_email' => 'julie@artsupplydepo.test',
            'po_number' => '3848',
            'issue_date' => '2026-11-20',
            'ship_to' => ['name' => 'Branch 2', 'address' => '12 Dock Rd', 'city' => 'Sylvania'],
            'line_items' => [
                ['upc' => '4511338002490', 'customer_code' => 'CM100-S', 'description' => 'BLACK', 'qty' => 2, 'quantity_unit' => 'boxes - 6 items', 'unit_price' => 3.14, 'line_total' => 18.84],
                ['description' => 'Smudged line', 'qty' => 0],
            ],
        ]);

        $this->assertTrue($po->isParsed(), implode(' ', $po->warnings));
        $this->assertSame('3848', $po->poNumber);
        $this->assertSame('2026-11-20', $po->poDate);
        $this->assertSame('julie@artsupplydepo.test', $po->buyerEmail);
        $this->assertSame('12 Dock Rd', $po->shipTo['address']);
        $this->assertSame('CM100-S', $po->lines[0]->customerCode);
        $this->assertSame(6, $po->lines[0]->unitsStatedInLabel());
        $this->assertFalse($po->lines[1]->readable, 'A line with no quantity is never given one.');
    }

    public function testEachPoOfAPdfKeepsItsOwnLines(): void
    {
        $po = $this->parser()->parseExtraction([
            'customer_name' => 'Harbor Art',
            'po_number' => '100',
            'ship_to' => ['city' => 'Monroe'],
            'line_items' => [['upc' => '4511338002490', 'qty' => 4]],
            'other_purchase_orders' => [
                ['po_number' => '101', 'ship_to' => ['city' => 'Reno'], 'line_items' => [['upc' => '4511338002490', 'qty' => 1]]],
                ['po_number' => '100', 'line_items' => [['upc' => '4511338002490', 'qty' => 2]]],
            ],
        ]);

        $this->assertSame('100', $po->poNumber);
        $this->assertSame([4.0, 2.0], array_column($po->lines, 'quantity'), 'Pages of one PO number are one PO.');
        $this->assertCount(1, $po->others);
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame('Harbor Art', $po->others[0]->buyerName);
        $this->assertSame('Reno', $po->others[0]->shipTo['city']);
        $this->assertSame([1.0], array_column($po->others[0]->lines, 'quantity'));
    }

    public function testAPoOfAPdfWithAnotherBuyerOrNoNumberStaysApart(): void
    {
        $line = [['upc' => '4511338002490', 'qty' => 1]];

        $po = $this->parser()->parseExtraction([
            'customer_name' => 'Harbor Art',
            'po_number' => '100',
            'line_items' => $line,
            'other_purchase_orders' => [
                ['po_number' => '100', 'customer_name' => 'Corner Shop', 'line_items' => $line],
                ['po_number' => '101', 'customer_email' => 'buyer@cornershop.test', 'line_items' => $line],
                ['po_number' => '', 'ship_to' => ['city' => 'Reno'], 'line_items' => $line],
                ['po_number' => '', 'line_items' => []],
            ],
        ]);

        $this->assertCount(1, $po->lines, 'The same number from another customer is another PO.');
        $this->assertCount(3, $po->others, 'An entry with no number and no lines is nothing.');
        $this->assertSame('Corner Shop', $po->others[0]->buyerName);
        $this->assertSame('buyer@cornershop.test', $po->others[1]->buyerEmail);
        $this->assertNull($po->others[1]->buyerName, 'Another buyer never gets the first one\'s name.');
        $this->assertNull($po->others[2]->poNumber);
        $this->assertSame('Reno', $po->others[2]->shipTo['city']);
    }

    public function testASheetRepeatingAPoWithBlankPoCellsIsNotReadAgain(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4\n,4511338008225,6",
            "PO#,UPC,Qty\n,4511338008225,6",
        ));

        $this->assertSame([4.0, 6.0], array_column($po->lines, 'quantity'));
        $this->assertStringContainsString('repeats products', implode(' ', $po->warnings));
    }

    public function testNumberlessPoKeysFollowTheAddressDateAndPriceAcrossRetries(): void
    {
        $order = static fn (string $street, string $date, float $price): ParsedCustomerPo => new ParsedCustomerPo(
            status: CustomerPoParseStatusEnum::PARSED,
            format: 'pdf',
            lines: [new ParsedCustomerPoLine(
                position: 1,
                raw: [],
                sku: 'ABC',
                quantity: 2,
                unitPrice: $price,
            )],
            poDate: $date,
            buyerName: 'Buyer',
            shipTo: ['street' => $street, 'zip' => '89501'],
        );
        $orders = [
            $order('Main', '2026-01-01', 5),
            $order('Oak', '2026-01-01', 5),
            $order('Main', '2026-01-02', 5),
            $order('Main', '2026-01-01', 6),
        ];
        $keys = ParsedCustomerPo::keysInFile($orders);

        $this->assertCount(4, array_unique($keys));
        $this->assertSame(array_reverse($keys), ParsedCustomerPo::keysInFile(array_reverse($orders)));
    }

    public function testANumberOnlySheetHeadsTheNextSheet(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);
        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4",
            "PO#,UPC,Qty\n101,,",
            "PO#,UPC,Qty\n,4511338002490,6",
        ));

        $this->assertSame([4.0], array_column($po->lines, 'quantity'));
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame([6.0], array_column($po->others[0]->lines, 'quantity'));
    }

    public function testASeparatePoWithNoQuantitiesIsAssessedOnItsOwn(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);
        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4",
            "PO#,UPC,Qty\n101,4511338008225,",
        ));

        $this->assertTrue($po->isParsed());
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertFalse($po->others[0]->isParsed());
    }

    public function testATableWithAPoNumberColumnIsOneOrderPerNumber(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4\n,4511338008225,6",
            "PO#,UPC,Qty\n101,4511338002490,1",
        ));

        $this->assertSame('100', $po->poNumber);
        $this->assertSame([4.0, 6.0], array_column($po->lines, 'quantity'), 'A blank cell belongs to the PO above.');
        $this->assertCount(1, $po->others);
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame([1], array_column($po->others[0]->lines, 'position'));
        $this->assertSame([], $po->others[0]->warnings, 'Another PO\'s sheet is not a continuation.');
    }

    public function testAHeaderPrintedOnALaterPageOfAPoIsKept(): void
    {
        $line = [['upc' => '4511338002490', 'qty' => 1]];

        $po = $this->parser()->parseExtraction([
            'po_number' => '100',
            'line_items' => $line,
            'other_purchase_orders' => [
                ['po_number' => '100', 'customer_name' => 'Harbor Art', 'ship_to' => ['city' => 'Reno'], 'line_items' => $line],
            ],
        ]);

        $this->assertSame('Harbor Art', $po->buyerName);
        $this->assertSame('Reno', $po->shipTo['city']);
        $this->assertCount(2, $po->lines);
        $this->assertSame([], $po->others);
    }

    public function testARowWithOnlyAPoNumberHeadsItsBlockAndATotalDoesNot(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4\n101,,\n,4511338008225,6\nTotal 10,,\n,4511338002483,2",
        ));

        $this->assertSame([4.0], array_column($po->lines, 'quantity'));
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame([6.0, 2.0], array_column($po->others[0]->lines, 'quantity'));
        $this->assertCount(1, $po->others);
    }

    public function testAPoThatCannotBeReadDoesNotStopTheOtherPosOfTheTable(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,\n101,4511338008225,6",
        ));

        $this->assertFalse($po->isParsed());
        $this->assertSame('100', $po->poNumber);
        $this->assertTrue($po->others[0]->isParsed(), implode(' ', $po->others[0]->warnings));
        $this->assertSame([6.0], array_column($po->others[0]->lines, 'quantity'));
    }

    public function testTheSameBlankPoRowUnderAnotherPoNumberIsNotACopy(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4",
            "PO#,UPC,Qty\n,4511338008225,6",
            "PO#,UPC,Qty\n101,4511338002483,1",
            "PO#,UPC,Qty\n,4511338008225,6",
        ));

        $this->assertSame([4.0, 6.0], array_column($po->lines, 'quantity'));
        $this->assertSame('101', $po->others[0]->poNumber);
        $this->assertSame([1.0, 6.0], array_column($po->others[0]->lines, 'quantity'));
    }

    public function testBlankPoRowsAtTheTopOfARepeatedSheetAreNotDroppedSilently(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);
        $repeated = "PO#,UPC,Qty\n,4511338008225,2\n200,4511338002490,1";

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,4",
            $repeated,
            "PO#,UPC,Qty\n101,4511338002483,1",
            $repeated,
        ));

        $this->assertStringContainsString('Sheet "Sheet4" repeats products', implode(' ', $po->warnings));
    }

    public function testTheFirstSheetRepeatedUnderAnotherPoIsNotDroppedSilently(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);
        $first = "PO#,UPC,Qty\n,4511338008225,2\n100,4511338002490,1";

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            $first,
            "PO#,UPC,Qty\n101,4511338002483,1",
            $first,
        ));

        $this->assertStringContainsString('Sheet "Sheet3" repeats products', implode(' ', $po->warnings));
    }

    public function testAnUnreadablePoKeepsTheDoubtsOfTheFile(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\n100,4511338002490,\n101,4511338008225,6",
            "PO#,UPC,Qty\n101,4511338008225,9",
        ));

        $this->assertFalse($po->isParsed());
        $this->assertFalse($po->needsReadingCheck);
        $this->assertStringContainsString('repeats products', implode(' ', $po->warnings));
    }

    public function testAPoNumberOfLettersOnlyStillSplitsTheOrders(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\nALPHA,4511338002490,4\nBETA,4511338008225,6",
        ));

        $this->assertSame('ALPHA', $po->poNumber);
        $this->assertSame('BETA', $po->others[0]->poNumber);
    }

    public function testARowWithOnlyAPoNumberOfLettersHeadsItsBlockAndANoteDoesNot(): void
    {
        $this->fakeColumnMap(['upc' => 'UPC', 'quantity' => 'Qty']);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            "PO#,UPC,Qty\nALPHA,,\n,4511338002490,4\nThank you for your order,,\nBETA,,\n,4511338008225,6",
        ));

        $this->assertSame('ALPHA', $po->poNumber);
        $this->assertSame([4.0], array_column($po->lines, 'quantity'));
        $this->assertSame('BETA', $po->others[0]->poNumber);
        $this->assertCount(1, $po->others);
    }

    public function testEachMissingPartOfTheShippingAddressComesFromALaterPage(): void
    {
        $line = [['upc' => '4511338002490', 'qty' => 1]];

        $po = $this->parser()->parseExtraction([
            'po_number' => '100',
            'ship_to' => ['name' => 'Harbor Art', 'city' => ''],
            'line_items' => $line,
            'other_purchase_orders' => [
                ['po_number' => '100', 'ship_to' => ['name' => 'Other', 'city' => 'Reno'], 'line_items' => $line],
            ],
        ]);

        $this->assertSame('Harbor Art', $po->shipTo['name']);
        $this->assertSame('Reno', $po->shipTo['city']);
    }

    public function testASlideDeckNeverReachesTheDocumentReader(): void
    {
        CustomerPoDocumentAgent::fake(fn () => $this->fail('A deck is not a PO format: nothing for the model to read.'));

        $po = $this->parser()->parseBytes(self::pptxBytes([1 => ['PO 3848', 'CM0-S x 2']]));

        $this->assertFalse($po->isParsed());
    }

    public function testAPdfIsReadFromItsStoredFileNotFromBytes(): void
    {
        $po = $this->parser()->parseBytes("%PDF-1.4\n%fake\n");

        $this->assertFalse($po->isParsed());
    }

    /**
     * The readers run on the platform's default Gemini model unless the tenant names one. A thinking level that
     * model refuses fails the whole request with a 400, and the faked agents above never send it.
     */
    public function testTheReadersAskTheirDefaultModelForAThinkingLevelItTakes(): void
    {
        foreach ([new CustomerPoColumnMapAgent(), new CustomerPoDocumentAgent()] as $agent) {
            $agent->setConfigurationWithoutAgent(app(Apps::class), $this->seller);

            $this->assertSame(
                ['generation_config' => ['thinking_level' => 'low']],
                $agent->providerOptions(Lab::Gemini),
                $agent::class
            );
        }
    }

    public function testChecksTheBarcodeCheckDigit(): void
    {
        $this->assertTrue(CustomerPoParser::isValidGtin('4511338002483'));
        $this->assertFalse(CustomerPoParser::isValidGtin('4511338002484'));
        $this->assertFalse(CustomerPoParser::isValidGtin('CMSK14IP00'));
    }

    public function testTheModelIsToldWhoTheSupplierIs(): void
    {
        $prompts = [];
        CustomerPoColumnMapAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['mapping' => self::SHEET_MAP, 'skip_row_patterns' => []];
        });

        $this->parser()->parseBytes(self::FIRST_SHEET);

        $this->assertStringContainsString("addressed to is {$this->seller->name}", $prompts[0]);
    }

    private function parser(): CustomerPoParser
    {
        return new CustomerPoParser(app(Apps::class), $this->seller, $this->user);
    }

    public function testReadsWholeATableWhoseColumnTitlesSitInOneCell(): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([$this->reading(total: 27.51)]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
        $this->assertSame('10001', $po->poNumber);
        $this->assertCount(2, $po->lines);
        $this->assertSame(6.0, $po->lines[1]->quantity);
        $this->assertNull($po->layoutId);
        $this->assertFalse($po->needsReadingCheck);
    }

    public function testAWholeReadingThatDoesNotAddUpToTheTotalWaitsForAPerson(): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([$this->reading(total: 99.0)]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES . "\nPO TOTAL,,99.00"));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('99', $po->warnings[0]);
    }

    public function testAWholeReadingThatSkipsALineWaitsForAPerson(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 8.67);
        array_pop($reading['lines']);
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('2 rows with a barcode, but 1 of them', $po->warnings[0]);
    }

    public function testAWholeReadingThatRepeatsOneLineInPlaceOfAnotherWaitsForAPerson(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 27.51);
        $reading['lines'][1]['upc'] = $reading['lines'][0]['upc'];
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of them were not read', $po->warnings[0]);
    }

    public function testAWholeReadingWithOneMisreadQuantityWaitsForAPerson(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 27.51);
        $reading['lines'][0]['quantity'] = 4;
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
    }

    public function testAWholeReadingWithNoTotalIsKeptOnlyWhenEveryLineIsABarcodeRow(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 27.51);
        unset($reading['po_total']);
        $extra = $reading;
        $extra['lines'][] = ['description' => 'No barcode', 'quantity' => 1, 'unit_price' => 1.0, 'line_total' => 1.0];
        StructuredRead::fake([$reading, $extra]);

        $proven = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));
        $unproven = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $proven->status, implode(' ', $proven->warnings));
        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $unproven->status);
    }

    public function testQuotedBarcodesInACsvStillCountAsRows(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 8.67);
        array_pop($reading['lines']);
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes(
            '"a","b","c","d","e"' . "\n" . '"4511338002483","3","2.89","8.67"' . "\n"
            . '"4511338002506","0","3.14","0"' . "\n"
        );

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of them were not read', implode(' ', $po->warnings));
    }

    #[TestWith([', '])]
    #[TestWith(["\t"])]
    public function testABarcodeInsideAQuotedDescriptionIsNotARowsBarcode(string $separator): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 8.67);
        array_pop($reading['lines']);
        $reading['lines'][0]['sku'] = '4511338002506';
        StructuredRead::fake([$reading]);

        $described = "\"5901234123457\",\"4511338002506{$separator}bonus\"\n";

        $po = $this->parser()->parseBytes(
            '"a","b","c","d","e"' . "\n" . '"4511338002483","3","2.89","8.67"' . "\n" . $described
        );

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of them were not read', implode(' ', $po->warnings));
    }

    public function testAPriceMissingOnOneLineOnlyWaitsForAPerson(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 27.51);
        unset($reading['lines'][1]['unit_price']);
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of the lines have no unit price', implode(' ', $po->warnings));
    }

    public function testLineTotalsWithNoUnitPriceAtAllWaitForAPerson(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 8.67);
        array_pop($reading['lines']);
        unset($reading['lines'][0]['unit_price']);
        $reading['lines'][0]['quantity'] = 2;
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes('"a","b","c","d","e"' . "\n" . '"4511338002483","x","3"' . "\n");

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of the lines have no unit price', implode(' ', $po->warnings));
    }

    public function testOneLineCarryingTwoRowsBarcodesDoesNotCoverBoth(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 8.67);
        array_pop($reading['lines']);
        $reading['lines'][0]['sku'] = '4511338002506';
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of them were not read', implode(' ', $po->warnings));
    }

    public function testAPieceOfAQuotedCellIsNotABarcode(): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([$this->reading(total: 27.51)]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            self::ONE_CELL_TITLES . "\n" . ',,"""4511338002490",,WIDGET NOTE'
        ));

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
    }

    public function testAVeryLongQuotedCellDoesNotHideTheRestOfTheRow(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 8.67);
        array_pop($reading['lines']);
        StructuredRead::fake([$reading]);
        $long = str_repeat('a', 100000);

        $po = $this->parser()->parseBytes(
            '"a","b","c","d","e"' . "\n" . '"x","4511338002483","3","2.89","8.67"' . "\n"
            . "\"{$long}\",\"4511338002506\",\"6\",\"3.14\",\"18.84\"\n"
        );

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('1 of them were not read', implode(' ', $po->warnings));
    }

    public function testALineMustBePrintedOnItsOwnBarcodeRow(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 27.51);
        $reading['lines'][0] = ['upc' => '4511338002483', 'quantity' => 6, 'unit_price' => 3.14, 'line_total' => 18.84];
        $reading['lines'][1] = ['upc' => '4511338002506', 'quantity' => 3, 'unit_price' => 2.89, 'line_total' => 8.67];
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('2 of them were not read', implode(' ', $po->warnings));
    }

    public function testATotalThatIsNotPrintedProvesNothing(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 28.51);
        $reading['lines'][] = ['description' => 'Invented', 'quantity' => 1, 'unit_price' => 1.0, 'line_total' => 1.0];
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('no total to compare', implode(' ', $po->warnings));
    }

    #[TestWith(['po_number', 'PO-999888', 'PO number'])]
    #[TestWith(['buyer_email', 'someone@elsewhere.test', 'buyer email'])]
    #[TestWith(['buyer_name', 'Nobody Printed Ltd', 'buyer name'])]
    public function testAHeaderValueThatIsNotInTheFileWaitsForAPerson(string $field, string $value, string $name): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([[...$this->reading(total: 27.51), $field => $value]]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString("The {$name} read", implode(' ', $po->warnings));
        $this->assertTrue($po->needsReadingCheck);
        $this->assertNotSame($value, $po->poNumber);
        $this->assertNotSame($value, $po->buyerEmail);
        $this->assertNotSame($value, $po->buyerName);
    }

    #[TestWith([1, false])]
    #[TestWith([2, true])]
    public function testALineAmountIsNotTakenForThePoTotal(int $linesRead, bool $accepted): void
    {
        $this->fakeColumnMap([]);
        $lines = [
            ['description' => 'Widget', 'quantity' => 3, 'unit_price' => 2.89, 'line_total' => 8.67],
            ['description' => 'Gadget', 'quantity' => 6, 'unit_price' => 3.14, 'line_total' => 18.84],
        ];
        $total = $accepted ? 27.51 : 8.67;
        StructuredRead::fake([['lines' => array_slice($lines, 0, $linesRead), 'po_total' => $total]]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            '"a","b","c","d"' . "\n" . '"Widget","3","2.89","8.67"' . "\n" . '"Gadget","6","3.14","18.84"'
            . ($accepted ? "\n" . '"PO TOTAL","","","27.51"' : '')
        ));

        $this->assertSame(
            $accepted ? CustomerPoParseStatusEnum::PARSED : CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
            $po->status,
            implode(' ', $po->warnings)
        );
    }

    #[TestWith(['"PO TOTAL","","","8.67"', true])]
    #[TestWith(['"Grand Total:","","","8.67"', true])]
    #[TestWith(['"Total: $8.67","","",""', true])]
    #[TestWith(['"Subtotal","","","8.67"', false])]
    #[TestWith(['"SUB TOTAL:","","","8.67"', false])]
    #[TestWith(['"Total cereal","1","8.67","8.67"', false])]
    #[TestWith(['"Total: cereal","1","8.67","8.67"', false])]
    public function testOnlyARowLabelledAsTheTotalProvesTheReading(string $closingRow, bool $accepted): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([[
            'lines' => [['description' => 'Widget', 'quantity' => 3, 'unit_price' => 2.89, 'line_total' => 8.67]],
            'po_total' => 8.67,
        ]]);

        $po = $this->parser()->parseBytes(
            $this->xlsxFrom('"a","b","c","d"' . "\n" . '"Widget","3","2.89","8.67"' . "\n" . $closingRow)
        );

        $this->assertSame(
            $accepted ? CustomerPoParseStatusEnum::PARSED : CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
            $po->status,
            implode(' ', $po->warnings)
        );
    }

    #[TestWith([1, 2500.0, false])]
    #[TestWith([1000, 2.5, true])]
    public function testAGroupedNumberIsNeverReadAsOneOfItsPieces(int $quantity, float $price, bool $accepted): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([[
            'lines' => [
                ['upc' => '4511338002483', 'quantity' => $quantity, 'unit_price' => $price, 'line_total' => 2500.0],
            ],
            'po_total' => 2500.0,
        ]]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(
            '"a","b","c","d"' . "\n" . '"4511338002483","1,000","2.50","2,500.00"' . "\n"
            . '"PO TOTAL","","","2,500.00"'
        ));

        $this->assertSame(
            $accepted ? CustomerPoParseStatusEnum::PARSED : CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
            $po->status,
            implode(' ', $po->warnings)
        );
    }

    #[TestWith([2, 5.5, true])]
    #[TestWith([5.5, 2, false])]
    public function testAQuantityReadAsThePriceIsNotTakenAsRead(float $quantity, float $price, bool $accepted): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([[
            'lines' => [
                ['upc' => '4511338002483', 'quantity' => $quantity, 'unit_price' => $price, 'line_total' => 11.0],
            ],
            'po_total' => 11.0,
        ]]);

        $po = $this->parser()->parseBytes(
            $this->xlsxFrom("a,b,c,d\n4511338002483,2,5.5,11\nPO TOTAL,,,11")
        );

        $this->assertSame(
            $accepted ? CustomerPoParseStatusEnum::PARSED : CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL,
            $po->status,
            implode(' ', $po->warnings)
        );
    }

    public function testACodeThatIsNotInTheFileNeverReachesTheMatcher(): void
    {
        $this->fakeColumnMap([]);
        $reading = $this->reading(total: 27.51);
        $reading['lines'][0] = [...$reading['lines'][0], 'upc' => '4006381333931', 'customer_code' => '4511338002483'];
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertNull($po->lines[0]->upc);
        $this->assertSame('4511338002483', $po->lines[0]->customerCode);
        $this->assertStringContainsString('item codes read are not in the file', implode(' ', $po->warnings));
    }

    public function testAQuotedCsvValueOverTwoLinesIsOneRow(): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([[
            'lines' => [
                ['upc' => '4511338002483', 'quantity' => 2, 'unit_price' => 5.5, 'line_total' => 11.0],
            ],
            'po_total' => 11.0,
        ]]);

        $po = $this->parser()->parseBytes(
            "a,b,c,d,e\n4511338002483,\"WIDGET\nONE\",2,5.50,11.00\nPO TOTAL,,,,11.00\n"
        );

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
    }

    #[Group('serial')]
    public function testAPickedReaderWithItsOwnUrlNeverGetsTheAppsKey(): void
    {
        $app = app(Apps::class);
        $had = $app->get(ConfigurationEnum::AI_PROVIDER_KEY->value);
        $config = AgentLlmConfig::factory()->create([
            'apps_id' => $app->getId(),
            'companies_id' => $this->seller->getId(),
            'provider' => AgentLlmProviderEnum::OPENAI_LIKE->value,
            'model' => 'local-model',
            'api_key' => null,
            'base_uri' => 'https://llm.tenant.test/v1',
        ]);
        $this->seller->set(CustomerPoConfigurationEnum::LLM_CONFIG->value, $config->getId());
        $app->set(ConfigurationEnum::AI_PROVIDER_KEY->value, 'app-key');

        try {
            $agent = new CustomerPoDocumentAgent();
            $agent->setConfigurationWithoutAgent($app, $this->seller);
            $built = app(AiManager::class)->getInstanceConfig($agent->pickedLlm()->provider());

            $this->assertSame('https://llm.tenant.test/v1', $built['url']);
            $this->assertEmpty($built['key'] ?? null);
        } finally {
            $had === null
                ? $app->del(ConfigurationEnum::AI_PROVIDER_KEY->value)
                : $app->set(ConfigurationEnum::AI_PROVIDER_KEY->value, $had);
            $this->seller->del(CustomerPoConfigurationEnum::LLM_CONFIG->value);
        }
    }

    public function testASheetCutShortAlwaysWaits(): void
    {
        $this->fakeColumnMap([]);
        StructuredRead::fake([$this->reading(total: 27.51)]);

        $po = $this->parser()->parseBytes(
            $this->xlsxFrom(self::ONE_CELL_TITLES . str_repeat("\nfiller", FileTextExtractor::MAX_SPREADSHEET_ROWS))
        );

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        $this->assertStringContainsString('longer than what is read', implode(' ', $po->warnings));
    }

    public function testTheWholeTableIsReadByTheModelTheCompanyPicked(): void
    {
        $config = AgentLlmConfig::factory()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->seller->getId(),
            'provider' => AgentLlmProviderEnum::DEEPSEEK->value,
            'model' => 'deepseek-chat',
        ]);
        $this->seller->set(CustomerPoConfigurationEnum::LLM_CONFIG->value, $config->getId());
        $this->fakeColumnMap([]);
        StructuredRead::fake([$this->reading(total: 27.51)]);

        try {
            $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

            StructuredRead::assertPrompted(fn ($prompt): bool => $prompt->model === 'deepseek-chat');
        } finally {
            $this->seller->del(CustomerPoConfigurationEnum::LLM_CONFIG->value);
        }
    }

    public function testARowWithTwoBarcodesLeavesTheOtherRowItsOnlyOne(): void
    {
        $this->fakeColumnMap([]);
        $reading = [...$this->reading(total: 17.34), 'po_number' => null];
        $reading['lines'][1] = ['upc' => '4511338002506', 'quantity' => 3, 'unit_price' => 2.89, 'line_total' => 8.67];
        StructuredRead::fake([$reading]);

        $po = $this->parser()->parseBytes(
            '"a","b","c","d","e"' . "\n" . '"4511338002483","4511338002506","3","2.89","8.67"' . "\n"
            . '"4511338002483","x","3","2.89","8.67"' . "\n"
        );

        $this->assertSame(CustomerPoParseStatusEnum::PARSED, $po->status, implode(' ', $po->warnings));
    }

    public function testAFailedWholeReadingKeepsThePoWaiting(): void
    {
        Exceptions::fake();
        $this->fakeColumnMap([]);
        StructuredRead::fake(fn (): never => throw new RuntimeException('The answer was cut off.'));

        $po = $this->parser()->parseBytes($this->xlsxFrom(self::ONE_CELL_TITLES));

        $this->assertSame(CustomerPoParseStatusEnum::LAYOUT_DOUBTFUL, $po->status);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function testALaterPageSubtotalDoesNotReplaceTheTotal(): void
    {
        $line = ['upc' => '4511338002483', 'quantity' => 1, 'unit_price' => 1.0, 'line_total' => 1.0];
        CustomerPoDocumentAgent::fake([
            ['po_total' => 500.0, 'lines' => [$line]],
            ['po_total' => 40.0, 'lines' => [$line]],
        ]);

        $po = $this->parser()->parseText(str_repeat("item row\n", 2000));

        $this->assertSame(500.0, $po->statedTotal);
    }

    /**
     * @return array<string, mixed>
     */
    private function reading(float $total): array
    {
        return [
            'po_number' => '10001',
            'po_total' => $total,
            'lines' => [
                ['upc' => '4511338002483', 'quantity' => 3, 'unit_price' => 2.89, 'line_total' => 8.67],
                ['upc' => '4511338002506', 'quantity' => 6, 'unit_price' => 3.14, 'line_total' => 18.84],
            ],
        ];
    }

    /**
     * @param array<string, string> $mapping
     * @param list<string> $skip
     */
    private function fakeColumnMap(array $mapping, array $skip = []): void
    {
        CustomerPoColumnMapAgent::fake([['mapping' => $mapping, 'skip_row_patterns' => $skip]]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/fixtures/customer-po/' . $name));
    }

    /**
     * @param array<int, mixed> $lines
     */
    private function lineWithCode(array $lines, string $code): mixed
    {
        foreach ($lines as $line) {
            if ($line->customerCode === $code) {
                return $line;
            }
        }

        $this->fail("No line with code {$code}.");
    }

    private function layoutSaved(): bool
    {
        return FilesystemMapper::query()
            ->where('companies_id', $this->seller->getId())
            ->where('name', 'like', 'customer-po:%')
            ->exists();
    }

    private function xlsxFrom(string ...$csvs): string
    {
        $book = new Spreadsheet();

        foreach ($csvs as $index => $csv) {
            $sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle('Sheet' . ($index + 1));

            foreach (array_map('str_getcsv', explode("\n", trim($csv))) as $row => $cells) {
                foreach ($cells as $column => $value) {
                    $sheet->setCellValue([$column + 1, $row + 1], is_numeric($value) ? (float) $value : $value);
                }
            }
        }

        return $this->bytesOf($book);
    }

    private function bytesOf(Spreadsheet $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'po');
        new Xlsx($book)->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
