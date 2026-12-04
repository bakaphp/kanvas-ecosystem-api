<?php

declare(strict_types=1);

namespace Tests\Intelligence\Concerns;

use Imagick;

trait MakesTestImages
{
    /** Random pixels do not compress, so the PNG is about width × height × 3 bytes, like a full-size photo. */
    protected function noisePng(int $width, int $height): string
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

    protected function solidPng(int $width, int $height): string
    {
        $image = new Imagick();
        $image->newImage($width, $height, 'white');
        $image->setImageFormat('png');

        return $image->getImageBlob();
    }
}
