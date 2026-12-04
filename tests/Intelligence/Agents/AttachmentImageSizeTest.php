<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Imagick;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Intelligence\Agents\Support\ModelImage;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use Tests\TestCase;

/**
 * Regression for Bedrock Claude refusing a 14.9 MB PNG ("image exceeds 5 MB maximum") while a
 * message's files were being described: the image went to the model at full size.
 */
class AttachmentImageSizeTest extends TestCase
{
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

    private function noisePng(int $width, int $height): string
    {
        $image = new Imagick();
        $image->setSize($width, $height);
        $image->setFormat('rgb');
        $image->setOption('depth', '8');
        $image->readImageBlob(random_bytes($width * $height * 3));
        // Both, or the blob comes back as the raw RGB it was read as.
        $image->setFormat('png');
        $image->setImageFormat('png');

        return $image->getImageBlob();
    }

    private function solidPng(int $width, int $height): string
    {
        $image = new Imagick();
        $image->newImage($width, $height, 'white');
        $image->setImageFormat('png');

        return $image->getImageBlob();
    }
}
