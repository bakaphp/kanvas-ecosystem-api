<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Documents\Word;

use DOMElement;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;

/**
 * Where a text is in a document, and which of those places an edit may hang something on.
 */
class WordSearch
{
    private const int CONTEXT_BYTES = 80;

    private const int MATCHES_IN_ERROR = 10;

    /** Built-in style names stay in English in a translated Word; only their ids are translated. */
    private const string TABLE_OF_CONTENTS_STYLE = '/^(toc|contents) (\d|heading)/i';

    private const string HEADING_STYLE = '/^(heading \d|title|subtitle)/i';

    /**
     * One entry per paragraph holding the text. `occurrence` numbers the places an edit can be anchored to:
     * body paragraphs outside the table of contents, which repeats every heading and which Word rewrites.
     *
     * @return list<array{paragraph: DOMElement, part: string, count: int, occurrence: ?int, in_table_of_contents: bool, style: ?string, context: string}>
     */
    public static function matches(WordPackage $package, string $search): array
    {
        $matches = [];
        $occurrence = 0;

        if ($search === '') {
            return [];
        }

        foreach ($package->textParts() as $part => $entry) {
            foreach ($package->paragraphs($entry) as $paragraph) {
                $text = WordParagraph::text($paragraph);
                $position = strpos($text, $search);

                if ($position === false) {
                    continue;
                }

                $style = $package->styleOf($paragraph);
                $inContents = $style !== null && preg_match(self::TABLE_OF_CONTENTS_STYLE, $style) === 1;
                $contextStart = max(0, $position - self::CONTEXT_BYTES);
                $matches[] = [
                    'paragraph' => $paragraph,
                    'part' => $part,
                    'count' => substr_count($text, $search),
                    'occurrence' => $part === 'body' && ! $inContents ? ++$occurrence : null,
                    'in_table_of_contents' => $inContents,
                    'style' => $style,
                    'context' => mb_strcut(
                        $text,
                        $contextStart,
                        $position - $contextStart + strlen($search) + self::CONTEXT_BYTES,
                        'UTF-8'
                    ),
                ];
            }
        }

        return $matches;
    }

    /**
     * The one body paragraph a text names. Several candidates are refused unless `$occurrence` picks one.
     */
    public static function anchor(WordPackage $package, string $search, ?int $occurrence = null): DOMElement
    {
        $matches = self::matches($package, $search);
        $anchors = array_values(array_filter($matches, fn (array $match) => $match['occurrence'] !== null));

        if ($anchors === []) {
            throw WordParagraph::textNotFound($search);
        }

        if ($occurrence === null && count($anchors) > 1) {
            throw self::mismatch(
                '"' . $search . '" names ' . count($anchors) . ' paragraphs. Use a longer text that names only one, or '
                . 'pass its occurrence number.',
                $matches
            );
        }

        return $anchors[($occurrence ?? 1) - 1]['paragraph'] ?? throw self::mismatch(
            '"' . $search . '" has no occurrence ' . $occurrence . '.',
            $matches
        );
    }

    /**
     * What an inserted paragraph should look like: the anchor, or the text under it when the anchor is a
     * heading, so new text does not come out as one more heading.
     */
    public static function lookFor(WordPackage $package, DOMElement $anchor): ?DOMElement
    {
        if (! self::isHeading($package, $anchor)) {
            return $anchor;
        }

        for ($next = $anchor->nextSibling; $next !== null; $next = $next->nextSibling) {
            if (
                $next instanceof DOMElement
                && $next->localName === 'p'
                && WordParagraph::text($next) !== ''
                && ! self::isHeading($package, $next)
            ) {
                return $next;
            }
        }

        return null;
    }

    public static function mismatch(string $problem, array $matches): OneDriveException
    {
        $places = array_map(
            fn (array $match) => '- ' . $match['part']
                . ($match['in_table_of_contents'] ? ', table of contents' : '')
                . ($match['occurrence'] !== null ? ', occurrence ' . $match['occurrence'] : '')
                . ($match['count'] > 1 ? ', ' . $match['count'] . ' times' : '')
                . ': ' . $match['context'],
            array_slice($matches, 0, self::MATCHES_IN_ERROR)
        );

        return new OneDriveException(
            OneDriveErrorReasonEnum::MATCH_COUNT_MISMATCH,
            $problem . " Nothing was saved. Found in:\n" . implode("\n", $places)
        );
    }

    private static function isHeading(WordPackage $package, DOMElement $paragraph): bool
    {
        return preg_match(self::HEADING_STYLE, (string) $package->styleOf($paragraph)) === 1;
    }
}
