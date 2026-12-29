<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Documents;

use Baka\Support\Str;
use DOMElement;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Support\TemporaryFile;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Word\WordImages;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Word\WordPackage;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Word\WordParagraph;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Word\WordSearch;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Word\WordTables;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use SplObjectStorage;

/**
 * Edits go straight to the document's XML (never a PhpWord round-trip) so formatting the
 * caller did not touch survives when the result overwrites the user's file.
 */
class WordDocument
{
    private const int MAX_LISTED = 100;

    /**
     * The body, then each header and footer that has text under a "# Header" / "# Footer" line.
     */
    public static function readText(string $bytes): string
    {
        return WordPackage::read($bytes, function (WordPackage $package) {
            $texts = [];

            foreach ($package->textParts() as $part => $entry) {
                $text = implode("\n", array_map(WordParagraph::text(...), $package->paragraphs($entry)));

                if ($part === 'body') {
                    $texts[] = $text;
                } elseif (trim($text) !== '') {
                    $texts[] = '# ' . ucfirst($part) . "\n" . $text;
                }
            }

            return implode("\n", $texts);
        });
    }

    /**
     * What an edit needs to know first: where a text is, and the numbers of the tables and pictures.
     */
    public static function inspect(string $bytes, ?string $text = null, ?int $table = null): array
    {
        return WordPackage::read($bytes, function (WordPackage $package) use ($text, $table) {
            if ($table !== null) {
                return WordTables::content($package, $table);
            }

            if ($text !== null) {
                $matches = WordSearch::matches($package, $text);

                return [
                    'total' => array_sum(array_column($matches, 'count')),
                    'matches' => array_map(
                        fn (array $match) => array_diff_key($match, ['paragraph' => true]),
                        array_slice($matches, 0, self::MAX_LISTED)
                    ),
                ];
            }

            $tables = WordTables::summary($package);
            $images = WordImages::summary($package);

            return [
                'total_tables' => count($tables),
                'tables' => array_slice($tables, 0, self::MAX_LISTED),
                'total_images' => count($images),
                'images' => array_slice($images, 0, self::MAX_LISTED),
                'styles' => array_slice(array_values($package->paragraphStyles()), 0, self::MAX_LISTED),
            ];
        });
    }

    /**
     * Replaces in the body, headers and footers. A text found any other number of times than expected
     * (once, unless said otherwise) refuses the whole edit: the extra matches are ones nobody looked at.
     *
     * @param array<string, string> $replacements
     * @param array<string, int> $expectedMatches
     *
     * @return array{bytes: string, replaced: array<string, int>}
     */
    public static function replaceText(string $bytes, array $replacements, array $expectedMatches = []): array
    {
        $replaced = [];

        $edited = WordPackage::edit($bytes, function (WordPackage $package) use (
            $replacements,
            $expectedMatches,
            &$replaced
        ) {
            foreach ($replacements as $search => $replacement) {
                $search = (string) $search;
                $replacement = Str::stripInvalidXmlChars((string) $replacement);
                $matches = WordSearch::matches($package, $search);
                $count = array_sum(array_column($matches, 'count'));
                $expected = $expectedMatches[$search] ?? 1;

                if ($count === 0) {
                    throw WordParagraph::textNotFound($search);
                }

                if ($count !== $expected) {
                    throw WordSearch::mismatch(
                        '"' . $search . '" is in the document ' . $count . ' times, and ' . $expected . ' expected.',
                        $matches
                    );
                }

                foreach ($matches as $match) {
                    WordParagraph::replace($match['paragraph'], $search, $replacement);
                }

                foreach ($package->textParts() as $entry) {
                    foreach ($package->fallbackParagraphs($entry) as $copy) {
                        WordParagraph::replace($copy, $search, $replacement);
                    }
                }

                $replaced[$search] = $count;
            }
        });

        return ['bytes' => $edited, 'replaced' => $replaced];
    }

    /**
     * @param list<array{after: string, paragraphs: list<string>, occurrence?: int, style?: string}> $insertions
     */
    public static function insertParagraphs(string $bytes, array $insertions): string
    {
        return WordPackage::edit($bytes, function (WordPackage $package) use ($insertions) {
            // Every anchor is found before anything is added: new text may repeat another anchor's.
            $anchors = array_map(
                fn (array $insertion) => WordSearch::anchor(
                    $package,
                    $insertion['after'],
                    $insertion['occurrence'] ?? null
                ),
                $insertions
            );
            $lastAdded = new SplObjectStorage();

            foreach ($insertions as $index => $insertion) {
                $anchor = $anchors[$index];
                $styleId = isset($insertion['style']) ? $package->styleId($insertion['style']) : null;
                $look = $styleId === null ? WordSearch::lookFor($package, $anchor) : null;
                $new = [];

                foreach ($insertion['paragraphs'] as $text) {
                    $paragraph = WordParagraph::build($anchor->ownerDocument, $text, $look);

                    if ($styleId !== null) {
                        WordParagraph::setStyle($paragraph, $styleId);
                    }

                    $new[] = $paragraph;
                }

                WordParagraph::insertAllAfter($new, $anchor, $lastAdded);
            }
        });
    }

    /**
     * @param list<string> $paragraphs
     */
    public static function appendParagraphs(string $bytes, array $paragraphs): string
    {
        return WordPackage::edit($bytes, function (WordPackage $package) use ($paragraphs) {
            $body = $package->body();
            $last = $package->element('*[last()]', $body);
            $sectionProperties = $last instanceof DOMElement && $last->localName === 'sectPr' ? $last : null;

            foreach ($paragraphs as $text) {
                $body->insertBefore(WordParagraph::build($body->ownerDocument, (string) $text), $sectionProperties);
            }
        });
    }

    /**
     * Style and alignment apply to the whole paragraph; bold and italic only to the text named.
     *
     * @param list<array{text: string, occurrence?: int, style?: string, alignment?: string, bold?: bool, italic?: bool}> $changes
     */
    public static function format(string $bytes, array $changes): string
    {
        return WordPackage::edit($bytes, function (WordPackage $package) use ($changes) {
            foreach ($changes as $change) {
                $paragraph = WordSearch::anchor($package, $change['text'], $change['occurrence'] ?? null);

                if (isset($change['style'])) {
                    WordParagraph::setStyle($paragraph, $package->styleId($change['style']));
                }

                if (isset($change['alignment'])) {
                    WordParagraph::setAlignment($paragraph, $change['alignment']);
                }

                if (isset($change['bold']) || isset($change['italic'])) {
                    WordParagraph::emphasize(
                        $paragraph,
                        $change['text'],
                        bold: $change['bold'] ?? null,
                        italic: $change['italic'] ?? null
                    );
                }
            }
        });
    }

    /**
     * @param list<array{row: int, column: int, text: string}> $cells
     * @param list<list<string>> $newRows
     */
    public static function editTable(
        string $bytes,
        int $table,
        array $cells,
        array $newRows,
        ?int $afterRow = null
    ): string {
        return WordPackage::edit($bytes, fn (WordPackage $package) => WordTables::edit(
            $package,
            $table,
            $cells,
            $newRows,
            $afterRow
        ));
    }

    /**
     * @param list<array{jpeg: string, after?: string, occurrence?: int, replace?: int, caption?: string, width_cm?: float}> $images
     */
    public static function placeImages(string $bytes, array $images): string
    {
        return WordPackage::edit($bytes, fn (WordPackage $package) => WordImages::place($package, $images));
    }

    /**
     * @param list<string> $paragraphs
     */
    public static function create(array $paragraphs): string
    {
        $phpWord = new PhpWord();
        $section = $phpWord->addSection();

        foreach ($paragraphs as $text) {
            $text = Str::stripInvalidXmlChars((string) $text);
            // PhpWord writes text raw unless output escaping is on, so "&" or "<" would corrupt the file.
            $section->addText(
                Settings::isOutputEscapingEnabled() ? $text : htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            );
        }

        return TemporaryFile::withBytes('', function (string $path) use ($phpWord) {
            IOFactory::createWriter($phpWord, 'Word2007')->save($path);

            return TemporaryFile::contents($path);
        });
    }
}
