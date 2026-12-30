<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine\Concerns;

trait MakesTestVideos
{
    private function makeVideo(
        int $seconds = 3,
        string $size = '160x120',
        string $filter = 'null',
        int $soundSeconds = 0
    ): string {
        $sound = $soundSeconds > 0 ? "-f lavfi -i sine=duration={$soundSeconds} " : '';
        $path = sys_get_temp_dir() . '/' . uniqid('test_video_', true) . '.mp4';
        exec(
            "ffmpeg -loglevel error -y -f lavfi -i testsrc=duration={$seconds}:size={$size}:rate=10 {$sound}"
            . '-vf ' . escapeshellarg($filter) . ' -pix_fmt yuv420p ' . escapeshellarg($path),
            result_code: $exitCode
        );
        $this->assertSame(0, $exitCode, 'ffmpeg must be available to build the test video');

        return $path;
    }
}
