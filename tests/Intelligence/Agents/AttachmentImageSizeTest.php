<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Intelligence\Agents\Support\ModelImage;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use Tests\Intelligence\Concerns\MakesTestImages;
use Tests\TestCase;

/**
 * Regression for Bedrock Claude refusing a 14.9 MB PNG ("image exceeds 5 MB maximum") while a
 * message's files were being described: the image went to the model at full size.
 */
class AttachmentImageSizeTest extends TestCase
{
    use MakesTestImages;

    public function testAnImageOverTheLimitIsShrunkToAJpegUnderIt(): void
    {
        $png = $this->noisePng(2000, 1500);
        $this->assertGreaterThan(ModelImage::MAX_BYTES, strlen($png));

        $block = AttachmentDescriptionService::contentBlockFor($png, 'image/png');

        $this->assertInstanceOf(ImageContent::class, $block);
        $this->assertSame('image/jpeg', $block->mediaType);

        $bytes = base64_decode($block->content, true);
        $this->assertLessThanOrEqual(ModelImage::MAX_BYTES, strlen($bytes));

        [$width, $height] = getimagesizefromstring($bytes);
        $this->assertSame(1568, max($width, $height));
    }

    public function testAnImageTooWideIsShrunkEvenWhenItsBytesAreSmall(): void
    {
        $png = $this->solidPng(9000, 20);

        $block = AttachmentDescriptionService::contentBlockFor($png, 'image/png');

        $this->assertInstanceOf(ImageContent::class, $block);
        $this->assertSame('image/jpeg', $block->mediaType);
        [$width] = getimagesizefromstring(base64_decode($block->content, true));
        $this->assertSame(1568, $width);
    }

    public function testAnImageThatFitsGoesUntouched(): void
    {
        $png = $this->solidPng(200, 100);

        $block = AttachmentDescriptionService::contentBlockFor($png, 'image/png');

        $this->assertInstanceOf(ImageContent::class, $block);
        $this->assertSame('image/png', $block->mediaType);
        $this->assertSame(base64_encode($png), $block->content);
    }
}
