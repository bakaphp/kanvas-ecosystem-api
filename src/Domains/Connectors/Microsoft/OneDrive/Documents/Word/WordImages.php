<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Documents\Word;

use Baka\Support\Str;
use DOMElement;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use SplObjectStorage;

/**
 * Pictures are numbered from 1 in document order. New ones go in line with the text, in a paragraph of
 * their own.
 */
class WordImages
{
    private const string PICTURES = '//pic:pic[not(ancestor::mc:Fallback)][.//a:blip/@r:embed]';

    private const int EMU_PER_CM = 360000;

    private const int EMU_PER_TWIP = 635;

    /** Text area of an A4 page with 2.5 cm margins, for a document that does not say its own. */
    private const int DEFAULT_WIDTH = 16 * self::EMU_PER_CM;

    private const int DEFAULT_HEIGHT = 24 * self::EMU_PER_CM;

    /** Room for the caption under a picture as tall as the page. */
    private const float MAX_HEIGHT_SHARE = 0.85;

    /**
     * @return list<array{image: int, description: string, width_cm: float, height_cm: float, next_text: string}>
     */
    public static function summary(WordPackage $package): array
    {
        $summary = [];

        foreach ($package->elements(self::PICTURES) as $index => $picture) {
            [$width, $height] = self::sizeOf($package, $picture);
            $summary[] = [
                'image' => $index + 1,
                'description' => (string) $package->element(
                    'ancestor::wp:inline/wp:docPr | ancestor::wp:anchor/wp:docPr',
                    $picture
                )?->getAttribute('descr'),
                'width_cm' => round($width / self::EMU_PER_CM, 1),
                'height_cm' => round($height / self::EMU_PER_CM, 1),
                'next_text' => self::textAfter($package, $picture),
            ];
        }

        return $summary;
    }

    /**
     * @param list<array{jpeg: string, after?: string, occurrence?: int, replace?: int, caption?: string, width_cm?: float}> $images
     */
    public static function place(WordPackage $package, array $images): void
    {
        // Every place is found before anything is added: a caption may repeat an anchor's text.
        $pictures = $package->elements(self::PICTURES);
        $targets = array_map(
            fn (array $image) => isset($image['replace'])
                ? self::picture($pictures, $image['replace'])
                : WordSearch::anchor($package, $image['after'], $image['occurrence'] ?? null),
            $images
        );

        $lastAdded = new SplObjectStorage();

        foreach ($images as $index => $image) {
            $target = $targets[$index];

            if (isset($image['replace'])) {
                self::swap($package, $target, $image['jpeg']);

                continue;
            }

            WordParagraph::insertAllAfter(self::paragraphsFor($package, $image, $target), $target, $lastAdded);
        }
    }

    /**
     * @param list<DOMElement> $pictures
     */
    private static function picture(array $pictures, int $number): DOMElement
    {
        return $pictures[$number - 1] ?? throw new OneDriveException(
            OneDriveErrorReasonEnum::NOT_FOUND,
            'The document has ' . count($pictures) . ' pictures, and no picture ' . $number . '. Nothing was saved.'
        );
    }

    /**
     * The new picture takes the old one's place and is fitted inside its size, never stretched to it.
     */
    private static function swap(WordPackage $package, DOMElement $picture, string $jpeg): void
    {
        $blip = $package->element('.//a:blip', $picture);
        $oldId = $blip->getAttributeNS(WordPackage::RELATIONSHIP_NAMESPACE, 'embed');
        [$boxWidth, $boxHeight] = self::sizeOf($package, $picture);

        $blip->setAttributeNS(WordPackage::RELATIONSHIP_NAMESPACE, 'r:embed', $package->addJpeg($jpeg));

        // The old picture's crop, and the SVG Word would show instead of the new one.
        foreach ($package->elements('.//a:srcRect | .//a:blip/a:extLst', $picture) as $leftover) {
            $leftover->remove();
        }

        if ($boxWidth > 0 && $boxHeight > 0) {
            [$width, $height] = self::fit($jpeg, $boxWidth, $boxHeight);
            $sizes = $package->elements(
                'pic:spPr/a:xfrm/a:ext | ancestor::a:graphicData[pic:pic]/ancestor::wp:inline/wp:extent'
                . ' | ancestor::a:graphicData[pic:pic]/ancestor::wp:anchor/wp:extent',
                $picture
            );

            foreach ($sizes as $size) {
                $size->setAttribute('cx', (string) $width);
                $size->setAttribute('cy', (string) $height);
            }
        }

        $package->dropImageIfUnused($oldId);
    }

    /**
     * @return list<DOMElement>
     */
    private static function paragraphsFor(WordPackage $package, array $image, DOMElement $anchor): array
    {
        $document = $package->body()->ownerDocument;
        [$pageWidth, $pageHeight] = self::textArea($package, $anchor);
        [$width, $height] = self::fit(
            $image['jpeg'],
            isset($image['width_cm']) ? min((int) ($image['width_cm'] * self::EMU_PER_CM), $pageWidth) : $pageWidth,
            (int) ($pageHeight * self::MAX_HEIGHT_SHARE)
        );
        $caption = Str::trimToNull($image['caption'] ?? null);

        $paragraph = WordParagraph::build($document, '');
        WordParagraph::setAlignment($paragraph, 'center');
        $fragment = $document->createDocumentFragment();
        $fragment->appendXML(self::drawing(
            $package->addJpeg($image['jpeg']),
            self::nextDrawingId($package),
            $width,
            $height,
            $caption ?? ''
        ));
        $run = $paragraph->lastChild;
        $run->replaceChild($fragment, $run->lastChild);

        if ($caption === null) {
            return [$paragraph];
        }

        $captionParagraph = WordParagraph::build($document, $caption);
        $captionStyle = array_search('caption', array_map(mb_strtolower(...), $package->paragraphStyles()), true);

        if ($captionStyle !== false) {
            WordParagraph::setStyle($captionParagraph, (string) $captionStyle);
        }

        WordParagraph::setAlignment($captionParagraph, 'center');

        return [$paragraph, $captionParagraph];
    }

    private static function drawing(
        string $relationshipId,
        int $id,
        int $width,
        int $height,
        string $description
    ): string {
        $description = htmlspecialchars(Str::stripInvalidXmlChars($description), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $size = 'cx="' . $width . '" cy="' . $height . '"';

        return '<w:drawing xmlns:w="' . WordPackage::WORD_NAMESPACE . '"'
            . ' xmlns:wp="' . WordPackage::INLINE_NAMESPACE . '"'
            . ' xmlns:a="' . WordPackage::DRAWING_NAMESPACE . '"'
            . ' xmlns:pic="' . WordPackage::PICTURE_NAMESPACE . '"'
            . ' xmlns:r="' . WordPackage::RELATIONSHIP_NAMESPACE . '">'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent ' . $size . '/>'
            . '<wp:docPr id="' . $id . '" name="Picture ' . $id . '" descr="' . $description . '"/>'
            . '<a:graphic><a:graphicData uri="' . WordPackage::PICTURE_NAMESPACE . '"><pic:pic>'
            . '<pic:nvPicPr><pic:cNvPr id="' . $id . '" name="Picture ' . $id . '"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="' . $relationshipId . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext ' . $size . '/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing>';
    }

    private static function nextDrawingId(WordPackage $package): int
    {
        $ids = array_map(
            fn (DOMElement $properties) => (int) $properties->getAttribute('id'),
            $package->elements('//wp:docPr')
        );

        return max([0, ...$ids]) + 1;
    }

    /**
     * @return array{int, int} the largest size with the picture's proportions inside the box
     */
    private static function fit(string $jpeg, int $boxWidth, int $boxHeight): array
    {
        [$width, $height] = getimagesizefromstring($jpeg) ?: throw new OneDriveException(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            'A picture could not be read. Nothing was saved.'
        );
        $scale = min($boxWidth / $width, $boxHeight / $height);

        return [max(1, (int) ($width * $scale)), max(1, (int) ($height * $scale))];
    }

    /**
     * @return array{int, int}
     */
    private static function sizeOf(WordPackage $package, DOMElement $picture): array
    {
        $size = $package->element('pic:spPr/a:xfrm/a:ext', $picture)
            ?? $package->element('ancestor::wp:inline/wp:extent | ancestor::wp:anchor/wp:extent', $picture);

        return [(int) $size?->getAttribute('cx'), (int) $size?->getAttribute('cy')];
    }

    /**
     * A section keeps its page size at its end, so the one that applies is the next after the anchor.
     *
     * @return array{int, int}
     */
    private static function textArea(WordPackage $package, DOMElement $anchor): array
    {
        $section = $package->element('following::w:sectPr', $anchor);
        $page = $section === null ? null : $package->element('w:pgSz', $section);
        $margins = $section === null ? null : $package->element('w:pgMar', $section);

        if ($page === null || $margins === null) {
            return [self::DEFAULT_WIDTH, self::DEFAULT_HEIGHT];
        }

        $twips = fn (DOMElement $element, string $name) => abs(
            (int) $element->getAttributeNS(WordPackage::WORD_NAMESPACE, $name)
        );
        $width = $twips($page, 'w') - $twips($margins, 'left') - $twips($margins, 'right');
        $height = $twips($page, 'h') - $twips($margins, 'top') - $twips($margins, 'bottom');

        return $width > 0 && $height > 0
            ? [$width * self::EMU_PER_TWIP, $height * self::EMU_PER_TWIP]
            : [self::DEFAULT_WIDTH, self::DEFAULT_HEIGHT];
    }

    /**
     * Usually the caption, which is how a person tells one picture of a report from another.
     */
    private static function textAfter(WordPackage $package, DOMElement $picture): string
    {
        foreach ($package->elements('(ancestor::w:p[1]/following::w:p)[position() <= 3]', $picture) as $paragraph) {
            $text = trim(WordParagraph::text($paragraph));

            if ($text !== '') {
                return mb_strimwidth($text, 0, 120, '…', 'UTF-8');
            }
        }

        return '';
    }
}
