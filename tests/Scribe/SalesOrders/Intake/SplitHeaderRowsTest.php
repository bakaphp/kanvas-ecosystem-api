<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Kanvas\Scribe\SalesOrders\Intake\Services\SplitHeaderRows;
use PHPUnit\Framework\TestCase;

class SplitHeaderRowsTest extends TestCase
{
    public function testFoldsTwoHeaderRowsIntoOne(): void
    {
        $rows = [
            ['VENDOR:', null, null, 'SHIP TO:'],
            [],
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'MFG PART #', null, null, 'QTY', 'COST'],
            ['A1', 'A1', '4511338002483', 'ONE', '3', '2.89'],
            ['A2', 'A2', '4511338002506', 'TWO', '6', '3.14'],
        ];

        $collapsed = new SplitHeaderRows()->collapse($rows);

        $this->assertCount(5, $collapsed);
        $this->assertSame(['SKU', 'MFG PART #', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], $collapsed[2]);
        $this->assertSame($rows[4], $collapsed[3]);
    }

    public function testLeavesASingleRowHeaderUntouched(): void
    {
        $rows = [
            ['VENDOR:', null, 'SHIP TO:'],
            [],
            ['SKU', 'UPC', 'DESCRIPTION', 'QTY', 'COST'],
            ['A1', '4511338002483', 'ONE', '3', '2.89'],
            ['A2', '4511338002506', 'TWO', '6', '3.14'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testNumbersARepeatedLabel(): void
    {
        $rows = [
            ['QTY', 'QTY', 'ITEM'],
            [null, null, 'NAME', 'PRICE', 'EA'],
            ['3', '4', 'ONE', '2.89', 'EA'],
        ];

        $this->assertSame(['QTY', 'QTY (2)', 'ITEM NAME', 'PRICE', 'EA'], new SplitHeaderRows()->collapse($rows)[0]);
    }

    public function testIgnoresAPreambleRowThatHoldsTwoNumbers(): void
    {
        $rows = [
            ['PO', '10001', 'ACCOUNT', '20002'],
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'MFG PART #', null, null, 'QTY', 'COST'],
            ['A1', 'A1', '4511338002483', 'ONE', '3', '2.89'],
            ['A2', 'A2', '4511338002506', 'TWO', '6', '3.14'],
        ];

        $collapsed = new SplitHeaderRows()->collapse($rows);

        $this->assertSame($rows[0], $collapsed[0]);
        $this->assertSame(['SKU', 'MFG PART #', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], $collapsed[1]);
    }

    public function testKeepsATwoCellPreambleOutOfTheHeader(): void
    {
        $rows = [
            ['VENDOR:', 'ACME'],
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'MFG PART #', null, null, 'QTY', 'COST'],
            ['A1', 'A1', '4511338002483', 'ONE', '3', '2.89'],
            ['A2', 'A2', '4511338002506', 'TWO', '6', '3.14'],
        ];

        $collapsed = new SplitHeaderRows()->collapse($rows);

        $this->assertSame($rows[0], $collapsed[0]);
        $this->assertSame(['SKU', 'MFG PART #', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], $collapsed[1]);
    }

    public function testNeverGivesTwoColumnsTheSameLabel(): void
    {
        $rows = [
            ['QTY', 'QTY', 'QTY (2)', 'ITEM'],
            [null, null, null, 'NAME', 'PRICE', 'EA'],
            ['3', '4', '5', 'ONE', '2.89', 'EA'],
            ['6', '7', '8', 'TWO', '3.14', 'EA'],
        ];

        $labels = new SplitHeaderRows()->collapse($rows)[0];

        $this->assertSame(['QTY', 'QTY (3)', 'QTY (2)', 'ITEM NAME', 'PRICE', 'EA'], $labels);
        $this->assertSame($labels, array_values(array_unique($labels)));
    }

    public function testDoesNotFoldAProductRowWhoseQuantityIsAFormulaError(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', null, 'ONE', '#VALUE!', '#VALUE!'],
            ['A2', 'P2', '4511338002506', 'TWO', '6', '3.14'],
            ['A3', 'P3', '4511338002513', 'THREE', '2', '1.57'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testDoesNotFoldAProductRowWhoseQuantityIsAPlaceholder(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['WIDGET', 'BLUE', null, 'ONE', 'TBD', 'N/A'],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
            ['A3', 'P3', '4511338002520', 'THREE', '2', '1.57'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testDoesNotFoldAProductRowThatHoldsItemCodesAndATextQuantity(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', null, 'ONE', 'ASK', 'ASK'],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
            ['A3', 'P3', '4511338002520', 'THREE', '2', '1.57'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testDoesNotFoldAProductRowThatHasNoQuantityAndNoDigitInItsCode(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['WIDGET', 'BLUE', null, 'ONE', null, null],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
            ['A3', 'P3', '4511338002520', 'THREE', '2', '1.57'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testKeepsAThreeCellPreambleOutOfTheHeader(): void
    {
        $rows = [
            ['VENDOR:', 'ACME', null, 'SHIP TO:'],
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', '4511338002506', 'ONE', '3', '2.89'],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
        ];

        $collapsed = new SplitHeaderRows()->collapse($rows);

        $this->assertSame($rows[0], $collapsed[0]);
        $this->assertSame(['SKU', 'PART', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], $collapsed[1]);
    }

    public function testStillFoldsAHeaderWhoseLabelIsAHashSign(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            ['#', 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', '4511338002506', 'ONE', '3', '2.89'],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
        ];

        $this->assertSame(['SKU #', 'PART', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], new SplitHeaderRows()->collapse($rows)[0]);
    }

    public function testKeepsAHeaderWhoseColumnNamesAreNumbersUntouched(): void
    {
        $rows = [
            ['VENDOR', 'ACME', null, 'RETAIL'],
            ['BUYER', null, 'STORE', 'DOMESTIC'],
            ['SKU', '2025', '2026', 'PRICE'],
            ['A1', '3', '6', '2.89'],
            ['A2', '4', '7', '3.14'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testFoldsAHeaderWhenABlankRowSitsBetweenProductRows(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', '4511338002506', 'ONE', '3', '2.89'],
            [],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
            ['A3', 'P3', '4511338002520', 'THREE', '2', '1.57'],
        ];

        $collapsed = new SplitHeaderRows()->collapse($rows);

        $this->assertCount(5, $collapsed);
        $this->assertSame(['SKU', 'PART', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], $collapsed[0]);
        $this->assertSame($rows[2], $collapsed[1]);
        $this->assertSame([], $collapsed[2]);
    }

    public function testFoldsAHeaderBelowTwoPreambleRowsThatEachHoldNumbers(): void
    {
        $rows = [
            ['PO', '10001', 'ACCOUNT', '20002'],
            ['QTY', '5', 'BOX', '12'],
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', '4511338002506', 'ONE', '3', '2.89'],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
        ];

        $collapsed = new SplitHeaderRows()->collapse($rows);

        $this->assertSame($rows[0], $collapsed[0]);
        $this->assertSame($rows[1], $collapsed[1]);
        $this->assertSame(['SKU', 'PART', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'], $collapsed[2]);
    }

    public function testFoldsWhenTheFirstProductRowHoldsATextPrice(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', '4511338002506', 'ONE', '3', 'ASK'],
            ['A2', 'P2', '4511338002513', 'TWO', '6', '3.14'],
        ];

        $this->assertSame(
            ['SKU', 'PART', 'UPC', 'DESCRIPTION', 'ORDER QTY', 'COST'],
            new SplitHeaderRows()->collapse($rows)[0]
        );
    }

    public function testKeepsAHeaderOfNumericNamesBelowAPreambleUntouched(): void
    {
        $rows = [
            ['VENDOR', 'ACME', null, 'RETAIL'],
            ['BUYER', null, 'STORE', 'DOMESTIC'],
            ['SKU', '2025', '2026', '2027'],
            ['A1', '3', '6', '2.89'],
            ['A2', '4', '7', '3.14'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testFoldsAHeaderWhoseLabelsHoldDigits(): void
    {
        $rows = [
            ['SKU', null, 'EAN13', 'DESCRIPTION', 'ORDER'],
            [null, 'MFG PART #', null, null, 'QTY', 'COST'],
            ['A1', 'A1', '4511338002483', 'ONE', '3', '2.89'],
            ['A2', 'A2', '4511338002506', 'TWO', '6', '3.14'],
        ];

        $this->assertSame(
            ['SKU', 'MFG PART #', 'EAN13', 'DESCRIPTION', 'ORDER QTY', 'COST'],
            new SplitHeaderRows()->collapse($rows)[0]
        );
    }

    public function testKeepsAHeaderOfFiveDigitNamesBelowAPreambleUntouched(): void
    {
        $rows = [
            ['VENDOR', 'ACME', null, 'RETAIL'],
            ['BUYER', null, 'STORE', 'DOMESTIC'],
            ['SKU', '10001', '20002', '30003'],
            ['A1', '3', '6', '2.89'],
            ['A2', '4', '7', '3.14'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }

    public function testDoesNotFoldAnItemCodeRowWhenTheRowsBelowHoldWords(): void
    {
        $rows = [
            ['SKU', null, 'UPC', 'DESCRIPTION', 'ORDER'],
            [null, 'PART', null, null, 'QTY', 'COST'],
            ['A1', 'P1', null, 'ONE', 'ASK', 'ASK'],
            ['WIDGET', 'BLUE', '4511338002513', 'TWO', '6', '3.14'],
            ['GADGET', 'GREEN', '4511338002520', 'THREE', '2', '1.57'],
        ];

        $this->assertSame($rows, new SplitHeaderRows()->collapse($rows));
    }
}
