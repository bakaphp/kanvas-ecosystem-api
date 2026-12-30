<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Services;

use FFMpeg\Coordinate\TimeCode;
use FFMpeg\FFMpeg;
use FFMpeg\FFProbe;
use Illuminate\Support\Facades\File;
use RuntimeException;

class VideoFrameService
{
    protected const int PROBE_TIMEOUT_SECONDS = 30;

    public static function ffmpeg(): FFMpeg
    {
        // ffprobe has no limit of its own, and one that hangs would hold the worker until the queue kills it.
        return FFMpeg::create(probe: FFProbe::create(['timeout' => static::PROBE_TIMEOUT_SECONDS]));
    }

    /**
     * Of the picture, because the sound can run longer than the last frame.
     */
    public static function duration(string $path): float
    {
        $probe = static::ffmpeg()->getFFProbe();
        $picture = $probe->streams($path)->videos()->first()?->get('duration');

        return (float) ($picture ?? $probe->format($path)->get('duration'));
    }

    /**
     * @return array<int, string> raw JPEG bytes in playing order, spread evenly over the whole clip
     */
    public static function sample(string $path, int $count): array
    {
        $duration = self::duration($path);
        $video = static::ffmpeg()->open($path);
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

    /**
     * A model takes few pictures per request, so every picture is a square grid of frames.
     *
     * @throws RuntimeException when a part of the clip cannot be read
     *
     * @return array<int, string> raw JPEG bytes in playing order, the last frame of the clip included
     */
    public static function contactSheets(
        string $path,
        float $framesPerSecond,
        int $columns,
        int $frameEdge
    ): array {
        $directory = sys_get_temp_dir() . '/' . uniqid('contact_sheets_', true);
        File::makeDirectory($directory);
        $step = 1 / $framesPerSecond;
        $expectedFrames = max(1, (int) floor(self::duration($path) * $framesPerSecond));

        try {
            static::ffmpeg()->getFFMpegDriver()->command([
                '-y',
                '-i',
                $path,
                '-an',
                '-vf',
                // The last frame is held for one more step, because the frame rate alone can skip it.
                "tpad=stop_mode=clone:stop_duration={$step},fps={$framesPerSecond},"
                    . "scale=w='if(gte(iw,ih),{$frameEdge},-2)':h='if(gte(iw,ih),-2,{$frameEdge})',"
                    // One line for each frame, because a grid with missing frames looks like any last one.
                    . "metadata=mode=add:key=frame:value=1,metadata=mode=print:key=frame:file={$directory}/frames.txt,"
                    . "tile={$columns}x{$columns}:padding=6:color=white",
                '-fps_mode',
                'passthrough',
                '-q:v',
                '4',
                "{$directory}/%04d.jpg",
            ]);

            $frames = substr_count(File::get("{$directory}/frames.txt"), 'pts_time:');

            if ($frames < $expectedFrames) {
                throw new RuntimeException("Only {$frames} of {$expectedFrames} frames could be read");
            }

            return array_map(File::get(...), File::glob("{$directory}/*.jpg"));
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
