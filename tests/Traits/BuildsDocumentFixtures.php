<?php

declare(strict_types=1);

namespace Tests\Traits;

use ZipArchive;

trait BuildsDocumentFixtures
{
    /**
     * A one-page PDF with a real text layer and a correct xref table, so the parser reads it the way it
     * reads a file a user saved, not through its recovery path.
     */
    protected static function pdfBytes(string $text): string
    {
        $stream = 'BT /F1 12 Tf 72 720 Td (' . $text . ') Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R '
                . '/Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
    }

    /**
     * The deck shows the slides in the order given, as PowerPoint does after a slide is moved, while
     * each keeps the file its key names.
     *
     * @param array<int, list<string>> $slides paragraphs per slide, keyed by its file's number
     * @param bool $listed false leaves out the slide list, as some generators do
     */
    protected static function pptxBytes(array $slides, bool $listed = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pptx') . '.pptx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');

        $ids = '';
        $relationships = '';

        foreach (array_keys($slides) as $position => $number) {
            $ids .= '<p:sldId id="' . (256 + $position) . '" r:id="rId' . $number . '"/>';
            $relationships .= '<Relationship Id="rId' . $number . '" Target="slides/slide' . $number . '.xml"/>';
        }

        $zip->addFromString('ppt/presentation.xml', '<p:presentation><p:sldIdLst>' . $ids . '</p:sldIdLst></p:presentation>');

        if ($listed) {
            $zip->addFromString('ppt/_rels/presentation.xml.rels', '<Relationships>' . $relationships . '</Relationships>');
        }

        foreach ($slides as $number => $paragraphs) {
            $body = implode('', array_map(
                static fn (string $paragraph): string => '<a:p><a:r><a:t>' . $paragraph . '</a:t></a:r></a:p>',
                $paragraphs
            ));
            $zip->addFromString(
                'ppt/slides/slide' . $number . '.xml',
                '<p:sld><p:txBody>' . $body . '</p:txBody></p:sld>'
            );
        }

        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
