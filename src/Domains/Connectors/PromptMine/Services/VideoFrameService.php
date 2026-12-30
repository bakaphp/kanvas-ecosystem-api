<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Services;

use FFMpeg\Coordinate\TimeCode;
use FFMpeg\FFMpeg;
use FFMpeg\FFProbe;

class VideoFrameService
{
    public static function duration(string $path): float
    {
        return (float) FFProbe::create()->format($path)->get('duration');
    }

    /**
     * @return array<int, string> raw JPEG bytes in playing order, spread evenly over the whole clip
     */
    public static function sample(string $path, int $count): array
    {
        $duration = self::duration($path);
        $video = FFMpeg::create()->open($path);
        $frames = [];

        for ($sample = 1; $sample <= $count; $sample++) {
            $second = $duration > 0 ? $duration * $sample / ($count + 1) : 0;
            // image2pipe streams the MJPEG frame to stdout, so no temp file is written or read back.
            $bytes = $video->frame(TimeCode::fromSeconds($second))->save('', false, true);

            if (is_string($bytes) && $bytes !== '') {
                $frames[] = $bytes;
            }
        }

        return $frames;
    }
}
