<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Services;

use Illuminate\Support\Facades\Process;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingContainerEnum;
use Kanvas\HumanResources\Meetings\Recordings\Exceptions\UnsupportedRecordingFormatException;

/**
 * Says what an uploaded recording really is. `mime_type` is the client's word, so the container is
 * read from the file's first bytes, held against the type the client named, and then proved by
 * ffprobe opening the file with that one demuxer and finding an audio track in it. Everything that
 * reads the file afterwards is pinned to the container found here.
 */
class RecordingContainerDetector
{
    public const int HEAD_BYTES = 16;

    public function detect(string $path, string $mimeType): RecordingContainerEnum
    {
        $container = $this->sniff((string) file_get_contents($path, length: self::HEAD_BYTES), $mimeType);

        $probe = Process::timeout(120)->run([
            'ffprobe', '-v', 'error', ...$container->inputOptions(),
            '-select_streams', 'a:0', '-show_entries', 'stream=codec_type,channels', '-of', 'csv=p=0', $path,
        ]);

        // A track with channels: the MP3 demuxer opens almost anything and then finds none in it.
        if ($probe->failed() || preg_match('/^audio,[1-9]/m', $probe->output()) !== 1) {
            throw new UnsupportedRecordingFormatException(
                'The recording could not be read as ' . $container->value . ' audio'
            );
        }

        return $container;
    }

    /**
     * The cheap half, for the first part of an upload in parts: the whole file is not there yet.
     */
    public function sniff(string $head, string $mimeType): RecordingContainerEnum
    {
        $container = RecordingContainerEnum::fromLeadingBytes($head);

        if ($container === null) {
            throw new UnsupportedRecordingFormatException(
                'The recording is not a WebM, MP4/M4A, MP3, WAV or Ogg file'
            );
        }

        if ($container !== RecordingContainerEnum::fromMimeType($mimeType)) {
            throw new UnsupportedRecordingFormatException(
                'The recording is a ' . $container->value . ' file, not the ' . $mimeType . ' it was sent as'
            );
        }

        return $container;
    }
}
