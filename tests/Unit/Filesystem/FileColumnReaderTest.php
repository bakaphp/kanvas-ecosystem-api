<?php

declare(strict_types=1);

namespace Tests\Unit\Filesystem;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Services\FileColumnReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCaseUnit;
use Tests\Traits\BuildsDocumentFixtures;

final class FileColumnReaderTest extends TestCaseUnit
{
    use BuildsDocumentFixtures;

    public function testAColumnOfAnExcel2WorkbookIsReadAsStored(): void
    {
        $bytes = self::biff2Bytes(
            [['Due'], [[44803.0, 1]]],
            ['General', 'yyyy-mm-dd'],
            pack('vvv', 0x0022, 2, 1),
        );

        $this->assertSame(['44803'], new FileColumnReader()->column($bytes, 'Due'));
    }

    public function testReadsAColumnFromASemicolonFileInWindows1252(): void
    {
        $csv = "Nivel;Persona;Empresa;\xC1rea;Email;Estado\n"
            . "VIP;JENNIFER NU\xD1EZ;Asociaci\xF3n Cibao;VENTAS;jennifer@example.com;Rebote\n"
            . "VIP;PEDRO PEREZ;Banco Uno;;pedro@example.com;Inv\xE1lido\n";

        $reader = new FileColumnReader();

        $this->assertSame(['jennifer@example.com', 'pedro@example.com'], $reader->column($csv, 'Email'));
        $this->assertSame(['JENNIFER NUÑEZ', 'PEDRO PEREZ'], $reader->column($csv, 'Persona'));
    }

    public function testAColumnIsFoundWhateverItsCaseOrAccents(): void
    {
        $csv = "Área,E-Mail\nVentas,a@example.com\n";
        $reader = new FileColumnReader();

        $this->assertSame(['Ventas'], $reader->column($csv, 'area'));
        $this->assertSame(['a@example.com'], $reader->column($csv, ' e-mail '));
    }

    public function testBlankCellsKeepTheirPlaceSoTheListLinesUpWithTheFile(): void
    {
        $csv = "Name,Email\nAna,ana@example.com\nLuis,\nMara,mara@example.com\n";

        $this->assertSame(
            ['ana@example.com', '', 'mara@example.com'],
            new FileColumnReader()->column($csv, 'Email'),
        );
    }

    public function testAnUnknownColumnNamesTheOnesTheFileHas(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Its columns are: Name, Email.');

        new FileColumnReader()->column("Name,Email\nAna,ana@example.com\n", 'Phone');
    }

    public function testPreviewGivesHeadersSampleRowsAndTheRowCount(): void
    {
        $csv = "Name;Email\n" . implode("\n", array_map(
            fn (int $i): string => "Person {$i};p{$i}@example.com",
            range(1, 40),
        ));

        $preview = new FileColumnReader()->preview($csv);

        $this->assertSame(['Name', 'Email'], $preview['headers']);
        $this->assertSame(['Person 1', 'p1@example.com'], $preview['sample_rows'][0]);
        $this->assertCount(3, $preview['sample_rows']);
        $this->assertSame(40, $preview['rows']);
    }

    /** A file too long to read a column from can still be described, which is when describing it matters most. */
    public function testPreviewCountsAFileOverTheRowLimitInsteadOfRefusingIt(): void
    {
        $csv = "Name,Email\n" . str_repeat("Ana,a@example.com\n", FileColumnReader::MAX_ROWS + 10);

        $this->assertSame(FileColumnReader::MAX_ROWS + 10, new FileColumnReader()->preview($csv)['rows']);
    }

    public function testProseIsNotATableHoweverManyCommasItHas(): void
    {
        $prose = "Dear team, here is the summary, as promised.\n\nFirst, sales rose.\n"
            . "Second, costs fell, though only slightly, and mostly in travel.\nRegards\n";

        $this->assertNull(new FileColumnReader()->preview($prose));
        $this->assertNull(new FileColumnReader()->preview('%PDF-1.4' . str_repeat("\n1 0 obj\n", 20)));
    }

    public function testAFileOverTheRowLimitIsRefusedNotReadInPart(): void
    {
        $csv = "Email\n" . str_repeat("a@example.com\n", FileColumnReader::MAX_ROWS + 1);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Split the file');

        new FileColumnReader()->column($csv, 'Email');
    }

    public function testADocumentIsNotATable(): void
    {
        $this->expectException(ValidationException::class);

        new FileColumnReader()->column('%PDF-1.4' . str_repeat("\n1 0 obj\n", 20), 'Email');
    }

    public function testReadsAColumnAndAPreviewFromASpreadsheet(): void
    {
        $xlsx = $this->xlsx([
            ['Nombre', 'Correo', 'Teléfono'],
            ['Ana', 'ana@example.com', '809-555-0001'],
            ['Luis', '', '809-555-0002'],
            ['Mara', 'mara@example.com', ''],
        ]);

        $reader = new FileColumnReader();

        $this->assertSame(['ana@example.com', '', 'mara@example.com'], $reader->column($xlsx, 'correo'));
        $this->assertSame(['809-555-0001', '809-555-0002'], $reader->column($xlsx, 'telefono'));

        $preview = $reader->preview($xlsx);

        $this->assertSame(['Nombre', 'Correo', 'Teléfono'], $preview['headers']);
        $this->assertSame(['Ana', 'ana@example.com', '809-555-0001'], $preview['sample_rows'][0]);
        $this->assertSame(3, $preview['rows']);
    }

    /**
     * @param list<list<string>> $rows
     */
    private function xlsx(array $rows): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray($rows);

        $path = tempnam(sys_get_temp_dir(), 'col') . '.xlsx';

        try {
            new Xlsx($book)->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
            @unlink(substr($path, 0, -5));
        }
    }
}
