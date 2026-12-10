<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Imagick;
use ImagickException;
use ImagickPixel;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\Agents\Support\ModelImage;
use Laravel\Ai\Files\Base64Image;
use Tests\TestCase;

/**
 * A JPEG receipt sent as a Document failed on Bedrock with "Document format is required", and an iPhone
 * photo sent as image/heic is refused by Bedrock, Anthropic and OpenAI with an error the provider
 * fallback does not retry. Size limits: AttachmentImageSizeTest.
 */
class ModelImageTest extends TestCase
{
    public function testAPortableImageThatFitsGoesUntouched(): void
    {
        $png = $this->imageBlob('png');

        $image = ModelImage::from($png, 'image/png');

        $this->assertNotNull($image);
        $this->assertSame('image/png', $image->mimeType);
        $this->assertSame($png, $image->bytes);
    }

    public function testAnIosPhotoIsSentAsJpeg(): void
    {
        $image = ModelImage::from($this->heicPhoto(), 'image/heic');

        $this->assertNotNull($image);
        $this->assertSame('image/jpeg', $image->mimeType);
        $this->assertSame('image/jpeg', FilesystemServices::detectMimeTypeFromBytes($image->bytes));
    }

    public function testAGifIsSentAsJpeg(): void
    {
        $image = ModelImage::from($this->imageBlob('gif'), 'image/gif');

        $this->assertNotNull($image);
        $this->assertSame('image/jpeg', FilesystemServices::detectMimeTypeFromBytes($image->bytes));
    }

    /**
     * ImageMagick's policy refuses a blob of 128 frames or more, and a screen recording saved as a GIF
     * runs longer than that. The first frame is all the agent needs.
     */
    public function testALongAnimationIsSentAsItsFirstFrame(): void
    {
        $image = ModelImage::from($this->animatedGif(frames: 200), 'image/gif');

        $this->assertNotNull($image);
        $this->assertSame('image/jpeg', FilesystemServices::detectMimeTypeFromBytes($image->bytes));
    }

    public function testBytesThatDoNotDecodeGiveNothing(): void
    {
        $this->assertNull(ModelImage::from("\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic", 'image/heic'));
    }

    public function testTheAttachmentCarriesTheImageAsSent(): void
    {
        $png = $this->imageBlob('png');

        $attachment = ModelImage::from($png, 'image/png')->toAttachment();

        $this->assertInstanceOf(Base64Image::class, $attachment);
        $this->assertSame('image/png', $attachment->mimeType());
        $this->assertSame($png, $attachment->content());
    }

    private function heicPhoto(): string
    {
        if (Imagick::queryFormats('HEIC') === []) {
            $this->markTestSkipped('This ImageMagick build has no HEIC coder.');
        }

        try {
            return $this->imageBlob('heic');
        } catch (ImagickException $e) {
            $this->markTestSkipped('This ImageMagick build decodes HEIC but cannot encode it: ' . $e->getMessage());
        }
    }

    /** Written by hand: ImageMagick cannot build a list this long under the same policy. */
    private function animatedGif(int $frames): string
    {
        $frame = "\x21\xF9\x04\x00\x05\x00\x00\x00"
            . "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";

        return "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF"
            . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"
            . str_repeat($frame, $frames)
            . "\x3B";
    }

    private function imageBlob(string $format): string
    {
        $image = new Imagick();
        $image->newImage(8, 8, new ImagickPixel('red'));
        $image->setImageFormat($format);

        try {
            return $image->getImageBlob();
        } finally {
            $image->clear();
        }
    }
}
