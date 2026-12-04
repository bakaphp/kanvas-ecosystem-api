<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Support;

use Kanvas\Filesystem\Services\ImageOptimizerService;
use Laravel\Ai\Files\Image;

/**
 * An image as every provider takes it, for both agent frameworks and any one-off model call.
 *
 * JPEG, PNG and WebP are the formats every provider reads. Bedrock, Anthropic and OpenAI refuse the
 * rest (HEIC, an iPhone's default photo, among them) and the refusal is not one the provider fallback
 * retries, so any other image goes out as JPEG.
 *
 * Claude, direct and on Bedrock, also refuses an image over 5 MB or 8000 px a side, and that fails the
 * whole request, not just the picture. A full-size phone photo or screenshot is over it, so it is
 * scaled to the 1568 px Claude reads at anyway. One that fits goes untouched: other models read the
 * full resolution.
 */
final class ModelImage
{
    /** Under 5 MB once base64 grows it by a third: the direct API counts the encoded size, Bedrock the raw. */
    public const int MAX_BYTES = 3_750_000;

    private const int MAX_SIDE = 8000;

    private const int SHRUNK_EDGE = 1568;

    private const array PORTABLE_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    private function __construct(
        public readonly string $bytes,
        public readonly string $mimeType,
    ) {
    }

    /**
     * Null when the bytes do not decode, or the image still does not fit once shrunk.
     */
    public static function from(string $bytes, string $mimeType): ?self
    {
        if (! in_array($mimeType, self::PORTABLE_TYPES, true)) {
            $bytes = ImageOptimizerService::shrinkBinaryToJpeg($bytes, self::MAX_SIDE);
            $mimeType = 'image/jpeg';

            if ($bytes === null) {
                return null;
            }
        }

        if (! self::needsShrinking($bytes)) {
            return new self($bytes, $mimeType);
        }

        $shrunk = ImageOptimizerService::shrinkBinaryToJpeg($bytes, self::SHRUNK_EDGE);

        if ($shrunk === null || strlen($shrunk) > self::MAX_BYTES) {
            return null;
        }

        return new self($shrunk, 'image/jpeg');
    }

    public function base64(): string
    {
        return base64_encode($this->bytes);
    }

    public function toAttachment(): Image
    {
        return Image::fromBase64($this->base64(), $this->mimeType);
    }

    private static function needsShrinking(string $bytes): bool
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return true;
        }

        $size = @getimagesizefromstring($bytes);

        return $size !== false && max($size[0], $size[1]) > self::MAX_SIDE;
    }
}
