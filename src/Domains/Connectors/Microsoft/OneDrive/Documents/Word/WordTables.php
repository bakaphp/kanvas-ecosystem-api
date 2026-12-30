<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Documents\Word;

use DOMElement;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;

/**
 * Tables are numbered from 1 in document order, and so are their rows and the cells of each row. A merged
 * cell counts as one, so rows of one table can have different numbers of cells.
 */
class WordTables
{
    private const string TABLES = '//w:tbl[not(ancestor::mc:Fallback)]';

    private const string CELL_PARAGRAPHS = 'w:p | w:sdt/w:sdtContent/w:p';

    private const string MERGED_INTO_ABOVE = 'w:tcPr/w:vMerge[not(@w:val="restart")]';

    private const int CELL_CHARS = 300;

    private const int MAX_ROWS = 200;

    /**
     * @return list<array{table: int, rows: int, first_row: list<string>}>
     */
    public static function summary(WordPackage $package): array
    {
        $summary = [];

        foreach ($package->elements(self::TABLES) as $index => $table) {
            $rows = self::rows($package, $table);
            $summary[] = [
                'table' => $index + 1,
                'rows' => count($rows),
                'first_row' => $rows === [] ? [] : self::rowText($package, $rows[0]),
            ];
        }

        return $summary;
    }

    /**
     * @return array{table: int, total_rows: int, rows: list<array{row: int, cells: list<string>}>}
     */
    public static function content(WordPackage $package, int $table): array
    {
        $rows = self::rows($package, self::table($package, $table));
        $content = [];

        foreach (array_slice($rows, 0, self::MAX_ROWS) as $index => $row) {
            $content[] = ['row' => $index + 1, 'cells' => self::rowText($package, $row)];
        }

        return ['table' => $table, 'total_rows' => count($rows), 'rows' => $content];
    }

    /**
     * @param list<array{row: int, column: int, text: string}> $cells
     * @param list<list<string>> $newRows each looks like the row it is added under
     * @param int|null $afterRow the last row when null
     */
    public static function edit(
        WordPackage $package,
        int $table,
        array $cells,
        array $newRows,
        ?int $afterRow = null
    ): void {
        $rows = self::rows($package, self::table($package, $table));

        foreach ($cells as $change) {
            $row = self::row($rows, $change['row']);
            $cell = self::cells($package, $row)[$change['column'] - 1]
                ?? throw self::missing('Row ' . $change['row'] . ' has no cell ' . $change['column']);

            if ($package->element('.//w:drawing | .//w:pict | .//w:tbl', $cell) !== null) {
                throw new OneDriveException(
                    OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                    'Row ' . $change['row'] . ', cell ' . $change['column'] . ' holds a picture or a table, which '
                    . 'writing text there would delete. Nothing was saved.'
                );
            }

            self::fill($package, $cell, $change['text']);
        }

        if ($newRows === []) {
            return;
        }

        $afterRow ??= count($rows);
        $previous = self::row($rows, $afterRow);
        $model = $previous;
        $cellsBelow = isset($rows[$afterRow]) ? self::cells($package, $rows[$afterRow]) : [];

        foreach ($newRows as $values) {
            $new = $model->cloneNode(true);

            foreach ($package->elements('.//w:tblHeader | .//w:bookmarkStart | .//w:bookmarkEnd', $new) as $unique) {
                $unique->remove();
            }

            foreach (iterator_to_array($new->attributes) as $attribute) {
                if (in_array($attribute->localName, ['paraId', 'textId'], true)) {
                    $new->removeAttributeNode($attribute);
                }
            }

            $newCells = self::cells($package, $new);

            if (count($values) > count($newCells)) {
                throw self::missing('A row of this table has ' . count($newCells) . ' cells, not ' . count($values));
            }

            foreach ($newCells as $index => $cell) {
                self::copyMerge($package, $cell, $cellsBelow[$index] ?? null);
                self::fill($package, $cell, $values[$index] ?? '');
            }

            WordParagraph::insertAfter($new, $previous);
            $previous = $new;
        }
    }

    /**
     * A row added in the middle of a vertical merge joins it; one added below the merge starts clean.
     */
    private static function copyMerge(WordPackage $package, DOMElement $cell, ?DOMElement $below): void
    {
        $merge = $package->element('w:tcPr/w:vMerge', $cell);

        if ($merge === null) {
            return;
        }

        if ($below !== null && $package->element(self::MERGED_INTO_ABOVE, $below) !== null) {
            $merge->removeAttributeNS(WordPackage::WORD_NAMESPACE, 'val');

            return;
        }

        $merge->remove();
    }

    /**
     * Keeps the look of the cell's first paragraph. A line break in the text makes a new paragraph.
     */
    private static function fill(WordPackage $package, DOMElement $cell, string $text): void
    {
        if ($text !== '' && $package->element(self::MERGED_INTO_ABOVE, $cell) !== null) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                'The cell for "' . $text . '" is merged with the one above it, so Word would not show the text. '
                . 'Write in the first cell of the merge. Nothing was saved.'
            );
        }

        $look = $package->element('w:p', $cell);
        $paragraphs = array_map(
            fn (string $line) => WordParagraph::build($cell->ownerDocument, $line, $look),
            explode("\n", $text)
        );

        foreach ($package->elements('*[not(self::w:tcPr)]', $cell) as $old) {
            $old->remove();
        }

        foreach ($paragraphs as $paragraph) {
            $cell->appendChild($paragraph);
        }
    }

    /**
     * @return list<string>
     */
    private static function rowText(WordPackage $package, DOMElement $row): array
    {
        return array_map(
            fn (DOMElement $cell) => mb_strimwidth(
                implode("\n", array_map(WordParagraph::text(...), $package->elements(self::CELL_PARAGRAPHS, $cell))),
                0,
                self::CELL_CHARS,
                '…',
                'UTF-8'
            ),
            self::cells($package, $row)
        );
    }

    /**
     * A row or a cell can sit inside a content control instead of directly in the table, so they are found by
     * depth: one more table up means a nested table's own.
     *
     * @return list<DOMElement>
     */
    private static function rows(WordPackage $package, DOMElement $table): array
    {
        $depth = count($package->elements('ancestor-or-self::w:tbl', $table));

        return $package->elements('.//w:tr[count(ancestor::w:tbl) = ' . $depth . ']', $table);
    }

    /**
     * @return list<DOMElement>
     */
    private static function cells(WordPackage $package, DOMElement $row): array
    {
        $depth = count($package->elements('ancestor-or-self::w:tr', $row));

        return $package->elements('.//w:tc[count(ancestor::w:tr) = ' . $depth . ']', $row);
    }

    private static function table(WordPackage $package, int $number): DOMElement
    {
        $tables = $package->elements(self::TABLES);

        return $tables[$number - 1]
            ?? throw self::missing('The document has ' . count($tables) . ' tables, and no table ' . $number);
    }

    /**
     * @param list<DOMElement> $rows
     */
    private static function row(array $rows, int $number): DOMElement
    {
        return $rows[$number - 1]
            ?? throw self::missing('The table has ' . count($rows) . ' rows, and no row ' . $number);
    }

    private static function missing(string $problem): OneDriveException
    {
        return new OneDriveException(OneDriveErrorReasonEnum::NOT_FOUND, $problem . '. Nothing was saved.');
    }
}
