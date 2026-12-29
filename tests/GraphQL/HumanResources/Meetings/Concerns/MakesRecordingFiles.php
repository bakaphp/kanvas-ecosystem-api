<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings\Concerns;

use Illuminate\Support\Facades\Process;

/**
 * Real, tiny recordings made with ffmpeg: an upload is refused unless its bytes are the container its
 * mime type names, so made-up bytes no longer pass for one.
 */
trait MakesRecordingFiles
{
    /** @var array<string, string> */
    private static array $recordingBytes = [];

    /**
     * One second of a tone. `$extension` picks the container: webm, mp4, m4a, mp3, wav, ogg or aac.
     */
    private function recordingBytes(string $extension = 'webm', int $channels = 1): string
    {
        $key = $extension . ':' . $channels;

        if (isset(self::$recordingBytes[$key])) {
            return self::$recordingBytes[$key];
        }

        $path = sys_get_temp_dir() . '/meeting-fixture-' . uniqid() . '.' . $extension;
        $codec = match ($extension) {
            'webm', 'ogg' => ['-c:a', 'libopus'],
            'mp4', 'm4a', 'aac' => ['-c:a', 'aac'],
            'mp3' => ['-c:a', 'libmp3lame'],
            default => [],
        };
        $made = Process::run([
            'ffmpeg', '-y', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1',
            '-ac', (string) $channels, ...$codec, $path,
        ]);

        if ($made->failed()) {
            $this->markTestSkipped('ffmpeg could not make a ' . $extension . ' recording: ' . $made->errorOutput());
        }

        $bytes = (string) file_get_contents($path);
        unlink($path);

        return self::$recordingBytes[$key] = $bytes;
    }
}
