<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Documents\Word;

use Closure;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\Support\TemporaryFile;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use ZipArchive;

/**
 * An open .docx. Only the parts an edit touched are written back, so every other entry (styles,
 * numbering, media) keeps its original bytes.
 */
class WordPackage
{
    public const string WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    public const string RELATIONSHIP_NAMESPACE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    public const string DRAWING_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    public const string PICTURE_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/picture';
    public const string INLINE_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    private const string COMPATIBILITY_NAMESPACE = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
    private const string PACKAGE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const string CONTENT_TYPES = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const string BODY_ENTRY = 'word/document.xml';
    private const string BODY_RELATIONSHIPS_ENTRY = 'word/_rels/document.xml.rels';
    private const string CONTENT_TYPES_ENTRY = '[Content_Types].xml';
    private const string STYLES_ENTRY = 'word/styles.xml';

    /** @var array<string, DOMDocument> */
    private array $documents = [];

    /** @var array<string, string> what each part serialized to when it was opened */
    private array $openedAs = [];

    /** @var array<string, DOMXPath> */
    private array $queries = [];

    /** @var array<string, string>|null */
    private ?array $styles = null;

    private function __construct(private readonly ZipArchive $zip)
    {
    }

    /**
     * @template T
     *
     * @param Closure(self): T $callback
     *
     * @return T
     */
    public static function read(string $bytes, Closure $callback): mixed
    {
        return TemporaryFile::withBytes($bytes, function (string $path) use ($callback) {
            $package = self::open($path);

            try {
                return $callback($package);
            } finally {
                $package->zip->close();
            }
        });
    }

    /**
     * Nothing is written when the callback throws: the caller never sees the bytes of a half-made edit.
     *
     * @param Closure(self): mixed $callback
     */
    public static function edit(string $bytes, Closure $callback): string
    {
        return TemporaryFile::withBytes($bytes, function (string $path) use ($callback) {
            $package = self::open($path);
            $callback($package);

            foreach ($package->documents as $entry => $document) {
                $xml = $document->saveXML();

                if (md5($xml) !== $package->openedAs[$entry]) {
                    $package->zip->addFromString($entry, $xml);
                }
            }

            if (! $package->zip->close()) {
                throw new OneDriveException(
                    OneDriveErrorReasonEnum::REQUEST_FAILED,
                    'The edited document could not be written.'
                );
            }

            return TemporaryFile::contents($path);
        });
    }

    /**
     * The entries that hold text a reader sees, body first, keyed by what to call them.
     *
     * @return array<string, string>
     */
    public function textParts(): array
    {
        $parts = ['body' => self::BODY_ENTRY];

        foreach (['header', 'footer'] as $kind) {
            for ($index = 0; $index < $this->zip->numFiles; $index++) {
                $entry = (string) $this->zip->getNameIndex($index);

                if (preg_match('#^word/' . $kind . '(\d*)\.xml$#', $entry, $matches) === 1) {
                    $parts[trim($kind . ' ' . $matches[1])] = $entry;
                }
            }
        }

        return $parts;
    }

    /**
     * Every paragraph of a part, without the copies Word keeps for old versions (mc:Fallback): they repeat
     * a text box already counted.
     *
     * @return list<DOMElement>
     */
    public function paragraphs(string $entry = self::BODY_ENTRY): array
    {
        return $this->elements('//w:p[not(ancestor::mc:Fallback)]', entry: $entry);
    }

    /**
     * @return list<DOMElement>
     */
    public function fallbackParagraphs(string $entry): array
    {
        return $this->elements('//w:p[ancestor::mc:Fallback]', entry: $entry);
    }

    /**
     * @return list<DOMElement>
     */
    public function elements(string $query, ?DOMElement $within = null, string $entry = self::BODY_ENTRY): array
    {
        return iterator_to_array($this->query($entry)->query($query, $within), false);
    }

    public function element(string $query, ?DOMElement $within = null): ?DOMElement
    {
        return $this->elements($query, $within)[0] ?? null;
    }

    public function body(): DOMElement
    {
        return $this->element('/w:document/w:body')
            ?? throw new OneDriveException(OneDriveErrorReasonEnum::UNSUPPORTED_TYPE, 'The Word document has no body.');
    }

    /**
     * Paragraph styles, style id => name.
     *
     * @return array<string, string>
     */
    public function paragraphStyles(): array
    {
        if ($this->styles !== null) {
            return $this->styles;
        }

        $this->styles = [];

        if ($this->zip->locateName(self::STYLES_ENTRY) === false) {
            return $this->styles;
        }

        foreach ($this->elements('//w:style[@w:type="paragraph"]', entry: self::STYLES_ENTRY) as $style) {
            $id = $style->getAttributeNS(self::WORD_NAMESPACE, 'styleId');
            $name = $this->query(self::STYLES_ENTRY)->evaluate('string(w:name/@w:val)', $style);
            $this->styles[$id] = $name === '' ? $id : $name;
        }

        return $this->styles;
    }

    /**
     * The id for a style named by its name or its id: Word translates the ids ("Ttulo1") and not the names.
     */
    public function styleId(string $style): string
    {
        foreach ($this->paragraphStyles() as $id => $name) {
            if (in_array(mb_strtolower(trim($style)), [mb_strtolower((string) $id), mb_strtolower($name)], true)) {
                return (string) $id;
            }
        }

        throw new OneDriveException(
            OneDriveErrorReasonEnum::STYLE_NOT_FOUND,
            'The document has no paragraph style "' . $style . '". It has: '
            . implode(', ', array_slice($this->paragraphStyles(), 0, 60)) . '. Nothing was saved.'
        );
    }

    public function styleOf(DOMElement $paragraph): ?string
    {
        $id = $this->query(self::BODY_ENTRY, $paragraph)->evaluate('string(w:pPr/w:pStyle/@w:val)', $paragraph);

        return $id === '' ? null : $this->paragraphStyles()[$id] ?? $id;
    }

    /**
     * Stores the picture and returns the relationship id a drawing names it by.
     */
    public function addJpeg(string $bytes): string
    {
        $number = 1;
        while ($this->zip->locateName('word/media/kanvas' . $number . '.jpeg') !== false) {
            $number++;
        }

        $target = 'media/kanvas' . $number . '.jpeg';
        $this->zip->addFromString('word/' . $target, $bytes);
        $this->declareJpeg();

        $ids = array_map(fn (DOMElement $relationship) => $relationship->getAttribute('Id'), $this->relationships());
        $next = count($ids) + 1;
        while (in_array('rId' . $next, $ids, true)) {
            $next++;
        }

        $relationships = $this->document(self::BODY_RELATIONSHIPS_ENTRY);
        $relationship = $relationships->createElementNS(self::PACKAGE_RELATIONSHIPS, 'Relationship');
        $relationship->setAttribute('Id', 'rId' . $next);
        $relationship->setAttribute('Type', self::RELATIONSHIP_NAMESPACE . '/image');
        $relationship->setAttribute('Target', $target);
        $relationships->documentElement->appendChild($relationship);

        return 'rId' . $next;
    }

    /**
     * Takes a replaced picture out of the file, unless another place still shows it.
     */
    public function dropImageIfUnused(string $relationshipId): void
    {
        if (str_contains($this->document(self::BODY_ENTRY)->saveXML(), '"' . $relationshipId . '"')) {
            return;
        }

        foreach ($this->relationships() as $relationship) {
            if ($relationship->getAttribute('Id') !== $relationshipId) {
                continue;
            }

            $target = $relationship->getAttribute('Target');
            $relationship->remove();

            if (str_starts_with($target, 'media/') && ! $this->isReferenced($target)) {
                $this->zip->deleteName('word/' . $target);
            }
        }
    }

    private function isReferenced(string $target): bool
    {
        foreach ($this->relationships() as $relationship) {
            if ($relationship->getAttribute('Target') === $target) {
                return true;
            }
        }

        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $entry = (string) $this->zip->getNameIndex($index);

            if (
                str_ends_with($entry, '.rels')
                && $entry !== self::BODY_RELATIONSHIPS_ENTRY
                && str_contains((string) $this->zip->getFromIndex($index), $target)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<DOMElement>
     */
    private function relationships(): array
    {
        return iterator_to_array(
            $this->document(self::BODY_RELATIONSHIPS_ENTRY)
                ->getElementsByTagNameNS(self::PACKAGE_RELATIONSHIPS, 'Relationship'),
            false
        );
    }

    private function declareJpeg(): void
    {
        $types = $this->document(self::CONTENT_TYPES_ENTRY);

        foreach ($types->getElementsByTagNameNS(self::CONTENT_TYPES, 'Default') as $default) {
            if (strtolower($default->getAttribute('Extension')) === 'jpeg') {
                return;
            }
        }

        $default = $types->createElementNS(self::CONTENT_TYPES, 'Default');
        $default->setAttribute('Extension', 'jpeg');
        $default->setAttribute('ContentType', 'image/jpeg');
        $types->documentElement->insertBefore($default, $types->documentElement->firstChild);
    }

    /**
     * A paragraph can sit in a header, and an XPath only evaluates nodes of its own document.
     */
    private function query(string $entry, ?DOMElement $node = null): DOMXPath
    {
        if ($node !== null) {
            $entry = array_search($node->ownerDocument, $this->documents, true) ?: $entry;
        }

        return $this->queries[$entry] ??= self::xpath($this->document($entry));
    }

    private function document(string $entry): DOMDocument
    {
        return $this->documents[$entry] ??= $this->load($entry);
    }

    private function load(string $entry): DOMDocument
    {
        $xml = $this->zip->getFromName($entry);

        if ($xml === false) {
            throw self::notAWordDocument();
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                'The Word document content is not valid XML.'
            );
        }

        $this->openedAs[$entry] = md5($document->saveXML());

        return $document;
    }

    private static function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NAMESPACE);
        $xpath->registerNamespace('r', self::RELATIONSHIP_NAMESPACE);
        $xpath->registerNamespace('a', self::DRAWING_NAMESPACE);
        $xpath->registerNamespace('pic', self::PICTURE_NAMESPACE);
        $xpath->registerNamespace('wp', self::INLINE_NAMESPACE);
        $xpath->registerNamespace('mc', self::COMPATIBILITY_NAMESPACE);

        return $xpath;
    }

    private static function open(string $path): self
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            throw self::notAWordDocument();
        }

        return new self($zip);
    }

    private static function notAWordDocument(): OneDriveException
    {
        return new OneDriveException(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            'The file is not a Word (.docx) document.'
        );
    }
}
