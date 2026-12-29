<?php

declare(strict_types=1);

namespace Tests\Connectors\Microsoft\OneDrive;

use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use PhpOffice\PhpWord\IOFactory;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Edits on a report shaped like the ones clients keep: a table of contents that repeats the headings, a
 * header with the site's name, a table, and a section break.
 */
class WordDocumentEditingTest extends TestCase
{
    private const string NAMESPACES = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
        . ' xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"'
        . ' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"';

    private function report(): string
    {
        return $this->docx(
            $this->paragraph('Resultados', '<w:pStyle w:val="TDC1"/>')
            . $this->paragraph('Resultados', '<w:pStyle w:val="Ttulo1"/>')
            . $this->paragraph('Texto normal', '<w:jc w:val="both"/>', '<w:rPr><w:sz w:val="22"/></w:rPr>')
            . $this->paragraph('Fin de seccion', '<w:sectPr/>')
            . '<w:tbl><w:tblPr/><w:tblGrid/>'
            . $this->row(['Medida', 'Estado'], '<w:trPr><w:tblHeader/></w:trPr>')
            . $this->row(['Ruido', 'Cumple'])
            . '</w:tbl>'
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
            . '<w:pgMar w:top="1417" w:right="1701" w:bottom="1417" w:left="1701"/></w:sectPr>'
        );
    }

    private function paragraph(string $text, string $properties = '', string $runProperties = ''): string
    {
        return '<w:p><w:pPr>' . $properties . '</w:pPr><w:r>' . $runProperties . '<w:t>' . $text . '</w:t></w:r></w:p>';
    }

    private function row(array $cells, string $properties = ''): string
    {
        return '<w:tr w14:paraId="0A0A0A0A">' . $properties . implode('', array_map(
            fn (string $cell) => '<w:tc><w:tcPr><w:shd w:val="clear" w:fill="EEEEEE"/></w:tcPr>' . $this->paragraph($cell) . '</w:tc>',
            $cells
        )) . '</w:tr>';
    }

    private function docx(string $body, string $header = 'Estacion Norte'): string
    {
        $style = fn (string $id, string $name) => '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="'
            . $name . '"/></w:style>';

        return $this->zip(WordDocument::create(['x']), [
            'word/document.xml' => '<w:document ' . self::NAMESPACES . '><w:body>' . $body . '</w:body></w:document>',
            'word/header1.xml' => '<w:hdr ' . self::NAMESPACES . '>' . $this->paragraph($header) . '</w:hdr>',
            'word/styles.xml' => '<w:styles ' . self::NAMESPACES . '>' . $style('TDC1', 'toc 1')
                . $style('Ttulo1', 'heading 1') . $style('Descripcin', 'caption') . '</w:styles>',
        ]);
    }

    /**
     * @param array<string, string> $entries
     */
    private function zip(string $bytes, array $entries): string
    {
        return $this->onArchive($bytes, function (ZipArchive $zip) use ($entries) {
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, $content);
            }
        });
    }

    private function entry(string $bytes, string $name): string|false
    {
        $content = false;
        $this->onArchive($bytes, function (ZipArchive $zip) use ($name, &$content) {
            $content = $zip->getFromName($name);
        });

        return $content;
    }

    private function onArchive(string $bytes, callable $use): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kanvas-docx-test');

        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path));
            $use($zip);
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function body(string $bytes): string
    {
        return (string) $this->entry($bytes, 'word/document.xml');
    }

    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private function assertReason(OneDriveErrorReasonEnum $expected, callable $call): string
    {
        try {
            $call();
        } catch (OneDriveException $e) {
            $this->assertSame($expected, $e->reason, $e->getMessage());

            return $e->getMessage();
        }

        $this->fail('OneDriveException was not thrown');
    }

    public function test_headers_are_read_found_and_replaced(): void
    {
        $this->assertStringEndsWith("# Header 1\nEstacion Norte", WordDocument::readText($this->report()));
        $this->assertSame('header 1', WordDocument::inspect($this->report(), 'Estacion')['matches'][0]['part']);

        $result = WordDocument::replaceText($this->report(), ['Estacion Norte' => 'Estacion Sur']);

        $this->assertStringContainsString('Estacion Sur', (string) $this->entry($result['bytes'], 'word/header1.xml'));
    }

    public function test_inspect_tells_the_table_of_contents_from_the_heading(): void
    {
        $found = WordDocument::inspect($this->report(), 'Resultados');

        $this->assertSame(2, $found['total']);
        $this->assertSame([true, false], array_column($found['matches'], 'in_table_of_contents'));
        $this->assertSame([null, 1], array_column($found['matches'], 'occurrence'));
    }

    public function test_an_unexpected_number_of_matches_names_every_place(): void
    {
        $message = $this->assertReason(
            OneDriveErrorReasonEnum::MATCH_COUNT_MISMATCH,
            fn () => WordDocument::replaceText($this->report(), ['Resultados' => 'Hallazgos'])
        );

        $this->assertStringContainsString('body, table of contents: Resultados', $message);
        $this->assertStringContainsString('body, occurrence 1: Resultados', $message);
    }

    public function test_a_text_box_kept_twice_for_old_versions_counts_once_and_changes_in_both(): void
    {
        $box = $this->docx('<w:p><w:r><mc:AlternateContent><mc:Choice Requires="wps">' . $this->paragraph('Aviso')
            . '</mc:Choice><mc:Fallback>' . $this->paragraph('Aviso') . '</mc:Fallback></mc:AlternateContent></w:r></w:p>');

        $result = WordDocument::replaceText($box, ['Aviso' => 'Nota']);

        $this->assertSame(['Aviso' => 1], $result['replaced']);
        $this->assertStringNotContainsString('Aviso', $this->body($result['bytes']));
    }

    public function test_text_inserted_under_a_heading_looks_like_the_text_below_it(): void
    {
        $bytes = WordDocument::insertParagraphs($this->report(), [
            ['after' => 'Resultados', 'paragraphs' => ['Uno', 'Dos']],
            ['after' => 'Resultados', 'paragraphs' => ['Sub'], 'style' => 'Heading 1'],
        ]);

        $this->assertStringStartsWith("Resultados\nResultados\nUno\nDos\nSub\nTexto normal", WordDocument::readText($bytes));
        $this->assertMatchesRegularExpression(
            '#<w:p><w:pPr><w:jc w:val="both"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t [^>]*>Uno</w:t>#',
            $this->body($bytes)
        );
        $this->assertMatchesRegularExpression('#<w:pStyle w:val="Ttulo1"/></w:pPr><w:r><w:t [^>]*>Sub<#', $this->body($bytes));
    }

    public function test_an_inserted_paragraph_does_not_copy_a_section_break(): void
    {
        $bytes = WordDocument::insertParagraphs(
            $this->report(),
            [['after' => 'Fin de seccion', 'paragraphs' => ['Nuevo']]]
        );

        $this->assertSame(2, substr_count($this->body($bytes), '<w:sectPr'));
    }

    public function test_an_anchor_that_names_several_paragraphs_needs_an_occurrence(): void
    {
        $bytes = WordDocument::create(['Foto', 'Foto']);
        $insert = fn (array $extra) => WordDocument::insertParagraphs(
            $bytes,
            [['after' => 'Foto', 'paragraphs' => ['X']] + $extra]
        );

        $this->assertReason(OneDriveErrorReasonEnum::MATCH_COUNT_MISMATCH, fn () => $insert([]));
        $this->assertReason(OneDriveErrorReasonEnum::MATCH_COUNT_MISMATCH, fn () => $insert(['occurrence' => 3]));
        $this->assertSame("Foto\nFoto\nX", WordDocument::readText($insert(['occurrence' => 2])));
    }

    public function test_format_changes_only_the_text_named(): void
    {
        $bytes = WordDocument::format($this->report(), [
            ['text' => 'normal', 'bold' => true, 'alignment' => 'center'],
            ['text' => 'Fin de seccion', 'style' => 'caption'],
        ]);

        $this->assertMatchesRegularExpression(
            '#<w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:sz w:val="22"/></w:rPr><w:t [^>]*>Texto </w:t></w:r>'
            . '<w:r><w:rPr><w:b w:val="1"/><w:sz w:val="22"/></w:rPr><w:t[^>]*>normal</w:t></w:r></w:p>#',
            $this->body($bytes)
        );
        $this->assertStringContainsString('<w:pPr><w:pStyle w:val="Descripcin"/><w:sectPr/>', $this->body($bytes));
        $this->assertSame(WordDocument::readText($this->report()), WordDocument::readText($bytes));
    }

    public function test_an_unknown_style_lists_the_ones_there_are(): void
    {
        $message = $this->assertReason(
            OneDriveErrorReasonEnum::STYLE_NOT_FOUND,
            fn () => WordDocument::format($this->report(), [['text' => 'normal', 'style' => 'Cita']])
        );

        $this->assertStringContainsString('heading 1', $message);
    }

    public function test_table_cells_are_written_and_rows_added_with_the_look_of_the_one_above(): void
    {
        $bytes = WordDocument::editTable(
            $this->report(),
            table: 1,
            cells: [['row' => 2, 'column' => 2, 'text' => 'No cumple']],
            newRows: [['Agua', 'Cumple'], ['Residuos']],
        );

        $this->assertSame([
            ['row' => 1, 'cells' => ['Medida', 'Estado']],
            ['row' => 2, 'cells' => ['Ruido', 'No cumple']],
            ['row' => 3, 'cells' => ['Agua', 'Cumple']],
            ['row' => 4, 'cells' => ['Residuos', '']],
        ], WordDocument::inspect($bytes, table: 1)['rows']);
        $this->assertSame(8, substr_count($this->body($bytes), 'w:fill="EEEEEE"'));
        $this->assertSame(2, substr_count($this->body($bytes), 'w14:paraId'));
    }

    public function test_a_row_under_the_heading_row_is_not_a_heading_row(): void
    {
        $bytes = WordDocument::editTable(
            $this->report(),
            table: 1,
            cells: [],
            newRows: [['Aire', 'Cumple']],
            afterRow: 1,
        );

        $this->assertSame(1, substr_count($this->body($bytes), '<w:tblHeader'));
        $this->assertSame(['Aire', 'Cumple'], WordDocument::inspect($bytes, table: 1)['rows'][1]['cells']);
    }

    public function test_a_cell_merged_into_the_one_above_refuses_text_and_new_rows_below_it_do_not(): void
    {
        $cell = fn (string $merge, string $text) => '<w:tc><w:tcPr>' . $merge . '</w:tcPr>' . $this->paragraph($text) . '</w:tc>';
        $document = $this->docx(
            '<w:tbl><w:tr>' . $cell('<w:vMerge w:val="restart"/>', 'Zona') . $cell('', 'a') . '</w:tr>'
            . '<w:tr>' . $cell('<w:vMerge/>', '') . $cell('', 'b') . '</w:tr></w:tbl>'
        );
        $add = fn (array $row, ?int $afterRow = null) => WordDocument::editTable(
            $document,
            table: 1,
            cells: [],
            newRows: [$row],
            afterRow: $afterRow
        );

        $this->assertReason(OneDriveErrorReasonEnum::UNSUPPORTED_TYPE, fn () => WordDocument::editTable(
            $document,
            table: 1,
            cells: [['row' => 2, 'column' => 1, 'text' => 'oculto']],
            newRows: []
        ));
        $this->assertReason(OneDriveErrorReasonEnum::UNSUPPORTED_TYPE, fn () => $add(['oculto', 'x'], 1));
        $this->assertSame(2, substr_count($this->body($add(['Otra', 'c'])), '<w:vMerge'));
        $this->assertSame(1, substr_count($this->body($add(['', 'c'], 1)), 'w:val="restart"'));
        $this->assertSame(3, substr_count($this->body($add(['', 'c'], 1)), '<w:vMerge'));
    }

    public function test_rows_and_cells_inside_content_controls_are_counted(): void
    {
        $control = fn (string $content) => '<w:sdt><w:sdtContent>' . $content . '</w:sdtContent></w:sdt>';
        $nested = '<w:tbl>' . $this->row(['interna']) . '</w:tbl>';
        $document = $this->docx(
            '<w:tbl>' . $control($this->row(['Uno']))
            . '<w:tr>' . $control('<w:tc>' . $control($this->paragraph('Dos')) . '</w:tc>') . '</w:tr>'
            . '<w:tr><w:tc>' . $nested . $this->paragraph('Tres') . '</w:tc></w:tr></w:tbl>'
        );

        $bytes = WordDocument::editTable(
            $document,
            table: 1,
            cells: [['row' => 1, 'column' => 1, 'text' => 'Nuevo']],
            newRows: []
        );

        $this->assertSame([
            ['row' => 1, 'cells' => ['Nuevo']],
            ['row' => 2, 'cells' => ['Dos']],
            ['row' => 3, 'cells' => ['Tres']],
        ], WordDocument::inspect($bytes, table: 1)['rows']);
    }

    public function test_a_table_edit_out_of_range_is_refused(): void
    {
        $edit = fn (int $table, array $cells, array $rows) => fn () => WordDocument::editTable(
            $this->report(),
            $table,
            $cells,
            $rows
        );

        $this->assertReason(OneDriveErrorReasonEnum::NOT_FOUND, $edit(2, [], [['x']]));
        $this->assertReason(OneDriveErrorReasonEnum::NOT_FOUND, $edit(1, [['row' => 9, 'column' => 1, 'text' => 'x']], []));
        $this->assertReason(OneDriveErrorReasonEnum::NOT_FOUND, $edit(1, [], [['a', 'b', 'c']]));
    }

    public function test_a_picture_is_placed_with_its_caption_and_fits_the_page(): void
    {
        $bytes = WordDocument::placeImages($this->report(), [
            ['jpeg' => $this->jpeg(400, 200), 'after' => 'Texto normal', 'caption' => 'Foto 1 <a> & "b"', 'width_cm' => 10.0],
            ['jpeg' => $this->jpeg(100, 400), 'after' => 'Texto normal'],
        ]);

        [$wide, $tall] = WordDocument::inspect($bytes)['images'];
        $this->assertSame([10.0, 5.0], [$wide['width_cm'], $wide['height_cm']]);
        $this->assertSame('Foto 1 <a> & "b"', $wide['next_text']);
        $this->assertSame('Foto 1 <a> & "b"', $wide['description']);
        $this->assertLessThan(24.7, $tall['height_cm']);
        $this->assertEqualsWithDelta($tall['height_cm'] / 4, $tall['width_cm'], 0.1);
        $this->assertStringContainsString('<w:pStyle w:val="Descripcin"/>', $this->body($bytes));
        $this->assertStringContainsString('Extension="jpeg"', (string) $this->entry($bytes, '[Content_Types].xml'));
        $this->assertIsString($this->entry($bytes, 'word/media/kanvas2.jpeg'));
    }

    public function test_a_picture_fits_the_page_of_the_section_it_lands_in(): void
    {
        $section = fn (int $width) => '<w:sectPr><w:pgSz w:w="' . $width . '" w:h="16838"/>'
            . '<w:pgMar w:top="1000" w:right="1000" w:bottom="1000" w:left="1000"/></w:sectPr>';
        $document = $this->docx(
            $this->paragraph('Vertical') . $this->paragraph('Fin', $section(8000)) . $this->paragraph('Ancha') . $section(16000)
        );

        $images = WordDocument::inspect(WordDocument::placeImages($document, [
            ['jpeg' => $this->jpeg(400, 100), 'after' => 'Vertical'],
            ['jpeg' => $this->jpeg(400, 100), 'after' => 'Ancha'],
        ]))['images'];

        $this->assertEqualsWithDelta(6000 / 567, $images[0]['width_cm'], 0.1);
        $this->assertEqualsWithDelta(14000 / 567, $images[1]['width_cm'], 0.1);
    }

    public function test_a_replaced_picture_stays_in_the_file_while_a_header_shows_it(): void
    {
        $original = $this->zip(WordDocument::placeImages($this->report(), [
            ['jpeg' => $this->jpeg(400, 200), 'after' => 'Texto normal'],
        ]), ['word/_rels/header1.xml.rels' => '<Relationships><Relationship Id="rId9" Target="media/kanvas1.jpeg"/></Relationships>']);

        $bytes = WordDocument::placeImages($original, [['jpeg' => $this->jpeg(300, 300), 'replace' => 1]]);

        $this->assertIsString($this->entry($bytes, 'word/media/kanvas1.jpeg'));
    }

    public function test_a_replaced_picture_keeps_its_box_and_the_old_one_leaves_the_file(): void
    {
        $original = WordDocument::placeImages($this->report(), [
            ['jpeg' => $this->jpeg(400, 200), 'after' => 'Texto normal', 'width_cm' => 10.0],
        ]);

        $bytes = WordDocument::placeImages($original, [['jpeg' => $this->jpeg(300, 300), 'replace' => 1]]);

        $images = WordDocument::inspect($bytes)['images'];
        $this->assertCount(1, $images);
        $this->assertSame([5.0, 5.0], [$images[0]['width_cm'], $images[0]['height_cm']]);
        $this->assertFalse($this->entry($bytes, 'word/media/kanvas1.jpeg'));
        $this->assertStringNotContainsString('kanvas1', (string) $this->entry($bytes, 'word/_rels/document.xml.rels'));
        $this->assertReason(
            OneDriveErrorReasonEnum::NOT_FOUND,
            fn () => WordDocument::placeImages($original, [['jpeg' => $this->jpeg(1, 1), 'replace' => 2]])
        );
    }

    public function test_an_edited_document_still_opens(): void
    {
        $bytes = WordDocument::placeImages(
            WordDocument::create(['Uno', 'Dos']),
            [['jpeg' => $this->jpeg(40, 20), 'after' => 'Uno', 'caption' => 'Foto']]
        );
        $path = tempnam(sys_get_temp_dir(), 'kanvas-docx-test');

        try {
            file_put_contents($path, $bytes);
            $this->assertCount(1, IOFactory::load($path)->getSections());
        } finally {
            @unlink($path);
        }
    }
}
