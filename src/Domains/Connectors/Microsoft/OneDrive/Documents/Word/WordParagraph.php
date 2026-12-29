<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Documents\Word;

use Baka\Support\Str;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use SplObjectStorage;

/**
 * Text and formatting inside one w:p. Word splits a sentence into runs wherever formatting, spelling or an
 * edit changed, so text is matched on the whole paragraph and mapped back to the runs.
 */
class WordParagraph
{
    private const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    /** The schema fixes the order of these, and Word calls a file with another order corrupt. */
    private const array BEFORE_ALIGNMENT = [
        'pStyle',
        'keepNext',
        'keepLines',
        'pageBreakBefore',
        'framePr',
        'widowControl',
        'numPr',
        'suppressLineNumbers',
        'pBdr',
        'shd',
        'tabs',
        'suppressAutoHyphens',
        'kinsoku',
        'wordWrap',
        'overflowPunct',
        'topLinePunct',
        'autoSpaceDE',
        'autoSpaceDN',
        'bidi',
        'adjustRightInd',
        'snapToGrid',
        'spacing',
        'ind',
        'contextualSpacing',
        'mirrorIndents',
        'suppressOverlap',
    ];

    private const array BEFORE_BOLD = ['rStyle', 'rFonts'];

    private const array BEFORE_ITALIC = ['rStyle', 'rFonts', 'b', 'bCs'];

    /** What a copied paragraph must not bring along: a section break, or the record of a tracked change. */
    private const array NOT_COPIED = ['sectPr', 'pPrChange', 'rPr'];

    public static function text(DOMElement $paragraph): string
    {
        return implode('', array_column(self::segments($paragraph), 'text'));
    }

    public static function replace(DOMElement $paragraph, string $search, string $replacement): void
    {
        $from = 0;

        while (true) {
            $segments = self::segments($paragraph);
            $position = strpos(implode('', array_column($segments, 'text')), $search, $from);

            if ($position === false) {
                return;
            }

            $end = $position + strlen($search);
            $touched = self::segmentsBetween(
                $segments,
                $position,
                $end,
                $search
            );
            $firstSegment = $touched[0];
            $lastSegment = $touched[count($touched) - 1];
            $prefix = substr($firstSegment['text'], 0, $position - $firstSegment['start']);
            $suffix = substr($lastSegment['text'], $end - $lastSegment['start']);

            foreach ($touched as $segment) {
                self::setText($segment['node'], '');
            }

            if (count($touched) === 1) {
                self::setText($firstSegment['node'], $prefix . $replacement . $suffix);
            } else {
                self::setText($firstSegment['node'], $prefix . $replacement);
                self::setText($lastSegment['node'], $suffix);
            }

            $from = $position + strlen($replacement);
        }
    }

    /**
     * Null leaves that property as it is.
     */
    public static function emphasize(
        DOMElement $paragraph,
        string $search,
        ?bool $bold,
        ?bool $italic
    ): void {
        $from = 0;

        while (($position = strpos(self::text($paragraph), $search, $from)) !== false) {
            $end = $position + strlen($search);
            self::splitRunAt($paragraph, $position);
            self::splitRunAt($paragraph, $end);
            $named = self::segmentsBetween(
                self::segments($paragraph),
                $position,
                $end,
                $search
            );

            foreach ($named as $segment) {
                $properties = self::firstChildNamed($segment['node']->parentNode, 'rPr', create: true);

                if ($bold !== null) {
                    self::setProperty(
                        $properties,
                        'b',
                        $bold ? '1' : '0',
                        self::BEFORE_BOLD
                    );
                }

                if ($italic !== null) {
                    self::setProperty(
                        $properties,
                        'i',
                        $italic ? '1' : '0',
                        self::BEFORE_ITALIC
                    );
                }
            }

            $from = $end;
        }
    }

    public static function setStyle(DOMElement $paragraph, string $styleId): void
    {
        self::setProperty(
            self::firstChildNamed($paragraph, 'pPr', create: true),
            'pStyle',
            $styleId,
            []
        );
    }

    /**
     * @param string $alignment a w:jc value: left, center, right or both
     */
    public static function setAlignment(DOMElement $paragraph, string $alignment): void
    {
        self::setProperty(
            self::firstChildNamed($paragraph, 'pPr', create: true),
            'jc',
            $alignment,
            self::BEFORE_ALIGNMENT
        );
    }

    /**
     * A paragraph that looks like `$like`, the paragraph's own look included and its text's first run.
     */
    public static function build(DOMDocument $document, string $text, ?DOMElement $like = null): DOMElement
    {
        $paragraph = $document->createElementNS(WordPackage::WORD_NAMESPACE, 'w:p');
        $run = $document->createElementNS(WordPackage::WORD_NAMESPACE, 'w:r');

        $paragraphProperties = $like === null ? null : self::firstChildNamed($like, 'pPr');
        if ($paragraphProperties !== null) {
            $copy = $paragraphProperties->cloneNode(true);

            foreach (iterator_to_array($copy->childNodes) as $property) {
                if (in_array($property->localName, self::NOT_COPIED, true)) {
                    $copy->removeChild($property);
                }
            }

            $paragraph->appendChild($copy);
        }

        $likeRun = $like === null ? null : self::segments($like)[0]['node']->parentNode ?? null;
        $runProperties = $likeRun === null ? null : self::firstChildNamed($likeRun, 'rPr');
        if ($runProperties !== null) {
            $run->appendChild($runProperties->cloneNode(true));
        }

        $textNode = $document->createElementNS(WordPackage::WORD_NAMESPACE, 'w:t');
        self::setText($textNode, Str::stripInvalidXmlChars($text));
        $run->appendChild($textNode);
        $paragraph->appendChild($run);

        return $paragraph;
    }

    public static function insertAfter(DOMElement $new, DOMElement $reference): void
    {
        $reference->parentNode->insertBefore($new, $reference->nextSibling);
    }

    /**
     * `$lastAdded` holds what each anchor already got in this edit, so a second insertion after the same
     * anchor follows the first instead of landing before it.
     *
     * @param list<DOMElement> $new
     * @param SplObjectStorage<DOMElement, DOMElement> $lastAdded
     */
    public static function insertAllAfter(array $new, DOMElement $anchor, SplObjectStorage $lastAdded): void
    {
        foreach ($new as $paragraph) {
            self::insertAfter($paragraph, $lastAdded[$anchor] ?? $anchor);
            $lastAdded[$anchor] = $paragraph;
        }
    }

    public static function textNotFound(string $search): OneDriveException
    {
        return new OneDriveException(OneDriveErrorReasonEnum::TEXT_NOT_FOUND, 'Text not found: "' . $search . '"');
    }

    /**
     * The paragraph's run content in document order: w:t as its text, w:tab as "\t", w:br and w:cr
     * as "\n". Only children of w:r count (a w:tab under w:pPr/w:tabs is a tab-stop definition).
     * A paragraph can host nested paragraphs (text boxes); only nodes whose nearest w:p is this one
     * belong to it, or nested text would be read and replaced twice.
     *
     * @return list<array{node: DOMElement, text: string, marker: bool, start: int, end: int}>
     */
    private static function segments(DOMElement $paragraph): array
    {
        $xpath = new DOMXPath($paragraph->ownerDocument);
        $xpath->registerNamespace('w', WordPackage::WORD_NAMESPACE);
        $segments = [];
        $offset = 0;

        foreach ($xpath->query('.//w:r/w:t | .//w:r/w:tab | .//w:r/w:br | .//w:r/w:cr', $paragraph) as $node) {
            if (self::closestParagraph($node) !== $paragraph) {
                continue;
            }

            $text = match ($node->localName) {
                't' => $node->textContent,
                'tab' => "\t",
                default => "\n",
            };
            $segments[] = [
                'node' => $node,
                'text' => $text,
                'marker' => $node->localName !== 't',
                'start' => $offset,
                'end' => $offset + strlen($text),
            ];
            $offset += strlen($text);
        }

        return $segments;
    }

    /**
     * Tabs and breaks are run content, not text: a match across one is refused, because rewriting around
     * them would move them.
     *
     * @return non-empty-list<array{node: DOMElement, text: string, marker: bool, start: int, end: int}>
     */
    private static function segmentsBetween(
        array $segments,
        int $start,
        int $end,
        string $search
    ): array {
        $touched = array_values(array_filter(
            $segments,
            fn (array $segment) => $segment['start'] < $end && $segment['end'] > $start
        ));

        if ($touched === [] || in_array(true, array_column($touched, 'marker'), true)) {
            throw self::textNotFound($search);
        }

        return $touched;
    }

    /**
     * Makes a run boundary at a text offset, so formatting can start or stop there.
     */
    private static function splitRunAt(DOMElement $paragraph, int $offset): void
    {
        foreach (self::segments($paragraph) as $segment) {
            if ($offset < $segment['start'] || $offset >= $segment['end']) {
                continue;
            }

            $node = $segment['node'];

            if ($offset > $segment['start']) {
                $rest = $node->cloneNode(false);
                self::setText($rest, substr($segment['text'], $offset - $segment['start']));
                self::setText($node, substr($segment['text'], 0, $offset - $segment['start']));
                self::insertAfter($rest, $node);
                $node = $rest;
            }

            $run = $node->parentNode;
            $second = $run->cloneNode(false);
            $properties = self::firstChildNamed($run, 'rPr');

            if ($properties !== null) {
                $second->appendChild($properties->cloneNode(true));
            }

            while ($node !== null) {
                $next = $node->nextSibling;
                $second->appendChild($node);
                $node = $next;
            }

            self::insertAfter($second, $run);

            return;
        }
    }

    private static function setProperty(
        DOMElement $properties,
        string $name,
        string $value,
        array $predecessors
    ): void {
        $property = self::firstChildNamed($properties, $name);

        if ($property === null) {
            $after = null;
            foreach ($properties->childNodes as $child) {
                if (in_array($child->localName, $predecessors, true)) {
                    $after = $child;
                }
            }

            $property = $properties->ownerDocument->createElementNS(WordPackage::WORD_NAMESPACE, 'w:' . $name);
            $properties->insertBefore($property, $after === null ? $properties->firstChild : $after->nextSibling);
        }

        $property->setAttributeNS(WordPackage::WORD_NAMESPACE, 'w:val', $value);
    }

    /**
     * pPr and rPr are the only ones ever created here, and both must come first in their parent.
     */
    private static function firstChildNamed(DOMNode $parent, string $name, bool $create = false): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child->localName === $name && $child->namespaceURI === WordPackage::WORD_NAMESPACE) {
                return $child;
            }
        }

        if (! $create) {
            return null;
        }

        $element = $parent->ownerDocument->createElementNS(WordPackage::WORD_NAMESPACE, 'w:' . $name);
        $parent->insertBefore($element, $parent->firstChild);

        return $element;
    }

    private static function closestParagraph(DOMNode $node): ?DOMNode
    {
        for ($parent = $node->parentNode; $parent !== null; $parent = $parent->parentNode) {
            if ($parent->namespaceURI === WordPackage::WORD_NAMESPACE && $parent->localName === 'p') {
                return $parent;
            }
        }

        return null;
    }

    private static function setText(DOMElement $node, string $text): void
    {
        $node->textContent = $text;
        $node->setAttributeNS(self::XML_NAMESPACE, 'xml:space', 'preserve');
    }
}
