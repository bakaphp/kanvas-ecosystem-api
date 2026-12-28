<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Support;

use DOMDocument;
use DOMElement;
use DOMProcessingInstruction;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Services\FilesystemServices;

/**
 * Files a browser runs instead of just showing. An SVG has to display, so one that carries code is
 * refused; a web page or XML document is kept, but stored so the browser downloads it.
 */
final class BrowserActiveFile
{
    private const array DOWNLOAD_EXTENSIONS = ['html', 'htm', 'xhtml', 'shtml', 'xht', 'xml', 'xsl', 'xslt'];
    private const array DOWNLOAD_MIME_TYPES = ['text/html', 'application/xhtml+xml', 'text/xml', 'application/xml'];
    private const array CODE_ELEMENTS = ['script', 'handler', 'iframe', 'embed', 'object'];

    /** @var list<string> */
    private readonly array $extensions;
    private readonly string $mimeType;

    public function __construct(
        private readonly UploadedFile $file
    ) {
        $this->mimeType = FilesystemServices::detectMimeType((string) $file->getRealPath());
        $this->extensions = [strtolower($file->getClientOriginalExtension()), strtolower((string) $file->extension())];
    }

    public function assertSafe(): void
    {
        if ($this->isSvg() && $this->svgCarriesCode()) {
            throw new ValidationException('This SVG contains code or cannot be read. Export it as a plain image and try again.');
        }
    }

    /**
     * @return array<string, mixed> S3 reads ContentDisposition, Google Cloud Storage reads metadata
     */
    public function storageOptions(): array
    {
        $clientExtension = $this->extensions[0];
        $downloads = in_array($clientExtension, self::DOWNLOAD_EXTENSIONS, true) || (
            ! $this->isSvg() && (
                in_array($this->mimeType, self::DOWNLOAD_MIME_TYPES, true)
                || array_intersect($this->extensions, self::DOWNLOAD_EXTENSIONS) !== []
            )
        );

        return $downloads
            ? ['ContentDisposition' => 'attachment', 'metadata' => ['contentDisposition' => 'attachment']]
            : [];
    }

    private function isSvg(): bool
    {
        return $this->mimeType === 'image/svg+xml' || in_array('svg', $this->extensions, true);
    }

    private function svgCarriesCode(): bool
    {
        $content = (string) $this->file->getContent();

        if ($content === '') {
            return true;
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || $this->entitiesHideMarkup((string) $document->doctype?->internalSubset)) {
            return true;
        }

        $xpath = new DOMXPath($document);

        foreach ($xpath->query('//processing-instruction()') as $instruction) {
            if ($instruction instanceof DOMProcessingInstruction && $instruction->target === 'xml-stylesheet') {
                return true;
            }
        }

        foreach ($xpath->query('//*') as $element) {
            if ($element instanceof DOMElement && $this->elementCarriesCode($element)) {
                return true;
            }
        }

        return false;
    }

    private function elementCarriesCode(DOMElement $element): bool
    {
        if (in_array(strtolower($element->localName), self::CODE_ELEMENTS, true)) {
            return true;
        }

        foreach ($element->attributes as $attribute) {
            $value = strtolower((string) preg_replace('/[\s\x00-\x1f]+/', '', (string) $attribute->nodeValue));

            if (
                str_starts_with(strtolower($attribute->localName), 'on')
                || str_contains($value, 'javascript:')
                || preg_match('#data:(text/|application/|image/svg)#', $value) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Illustrator declares entities for its namespaces, which is fine. An entity holding markup, or one
     * read from elsewhere, would add elements this check never sees.
     */
    private function entitiesHideMarkup(string $internalSubset): bool
    {
        $declared = preg_match_all('/<!ENTITY/i', $internalSubset);
        $plain = preg_match_all('/<!ENTITY\s+[\w.:-]+\s+("[^"<&%]*"|\'[^\'<&%]*\')\s*>/', $internalSubset);

        return $declared !== $plain;
    }
}
