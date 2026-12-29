<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Transcripts\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingContainerEnum;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;

class RecordingAudioService
{
    /**
     * `gemini-transcribe-1` takes 15 minutes of audio per request once it separates speakers, so a
     * recording is cut at that.
     */
    public const int CHUNK_SECONDS = 900;

    public const string CHUNK_MIME_TYPE = 'audio/webm';

    private const int MAX_CHANNELS = 8;

    /**
     * How far back from the 15-minute mark a pause is looked for to cut at.
     */
    private const int CUT_SEARCH_SECONDS = 60;

    /**
     * Copies the recording next to the worker and cuts it into chunks small enough to ride inline in
     * a request: mono 16 kHz Opus at 32 kbps is about 4 MB per chunk, where the stereo original at
     * the client's bitrate would pass the inline limit. The bytes are whatever a client uploaded, so
     * the demuxer is pinned to the one of the container found in them when they arrived
     * (`RecordingContainerEnum::inputOptions()`) and ffmpeg may open nothing but that one file.
     *
     * A recording whose `channel_map` names its channels (the call on one, the microphone on the
     * other) is cut once per channel, so a voice is never mixed into the other side's audio. One
     * that turns out not to have those channels is read as a single mix.
     *
     * Chunks end at a pause, not at the 15-minute mark: cut mid-sentence, the model dropped the words
     * on both sides of the cut (measured 2026-12-29).
     *
     * @return list<array{path: string, offset_ms: int, part: int, channel: ?int}> in recording order
     */
    public function chunks(MeetingRecording $recording, string $workDir, bool $perChannel = true): array
    {
        File::ensureDirectoryExists($workDir);

        $container = $recording->container;
        $source = $workDir . '/source.' . $container->value;
        $stream = Storage::disk($recording->storage_disk)->readStream($recording->storage_key);

        if ($stream === null) {
            throw new ValidationException('The recording file is not in storage');
        }

        file_put_contents($source, $stream);
        fclose($stream);

        $channels = self::namedChannels($recording);

        $cuts = $this->pausesToCutAt($source, $container);

        if (! $perChannel || $channels === [] || max($channels) >= $this->channelsIn($source, $container)) {
            return $this->cut(
                $source,
                $container,
                $workDir,
                $cuts
            );
        }

        return array_merge(...array_map(
            fn (int $channel): array => $this->cut(
                $source,
                $container,
                $workDir,
                $cuts,
                $channel
            ),
            $channels,
        ));
    }

    /**
     * The seconds to cut at: for each chunk, the last pause before it would pass its length, or the
     * length itself when nobody pauses in its last minute. Empty for a recording that fits one chunk.
     *
     * @return list<float>
     */
    private function pausesToCutAt(string $source, RecordingContainerEnum $container): array
    {
        $result = Process::timeout(1800)->run([
            'ffmpeg', '-hide_banner', ...$container->inputOptions(), '-i', $source,
            '-vn', '-ac', '1', '-af', 'silencedetect=noise=-35dB:d=0.3', '-f', 'null', '-',
        ]);

        if ($result->failed()) {
            throw new ValidationException('The recording could not be read as audio: ' . trim($result->errorOutput()));
        }

        $log = $result->errorOutput();
        preg_match_all('/time=(\d+):(\d+):(\d+(?:\.\d+)?)/', $log, $times, PREG_SET_ORDER);
        preg_match_all('/silence_start: (-?[\d.]+)[\s\S]*?silence_end: ([\d.]+)/', $log, $silences, PREG_SET_ORDER);
        $last = end($times);
        $duration = $last === false ? 0.0 : $last[1] * 3600 + $last[2] * 60 + (float) $last[3];
        $pauses = array_map(static fn (array $silence): float => ((float) $silence[1] + (float) $silence[2]) / 2, $silences);
        $cuts = [];
        $from = 0.0;

        while ($duration - $from > self::CHUNK_SECONDS) {
            $limit = $from + self::CHUNK_SECONDS;
            $quiet = array_filter(
                $pauses,
                static fn (float $pause): bool => $pause > $limit - self::CUT_SEARCH_SECONDS && $pause <= $limit,
            );
            $from = $quiet === [] ? $limit : max($quiet);
            $cuts[] = $from;
        }

        return $cuts;
    }

    /**
     * How long a chunk this service cut is, for the record of what was sent to the model. Null when
     * ffprobe cannot tell.
     */
    public function seconds(string $path): ?float
    {
        $result = Process::timeout(120)->run([
            'ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-f', 'matroska',
            '-show_entries', 'format=duration', '-of', 'csv=p=0', $path,
        ]);
        $seconds = trim($result->output());

        return $result->successful() && is_numeric($seconds) ? round((float) $seconds, 3) : null;
    }

    /**
     * ffmpeg reads a channel the file does not have as silence, so the file is asked first.
     */
    private function channelsIn(string $source, RecordingContainerEnum $container): int
    {
        $result = Process::timeout(120)->run([
            'ffprobe', '-v', 'error', ...$container->inputOptions(),
            '-select_streams', 'a:0', '-show_entries', 'stream=channels', '-of', 'csv=p=0', $source,
        ]);

        return $result->successful() ? (int) trim($result->output()) : 1;
    }

    /**
     * @return list<int> the channel indexes to transcribe apart; empty for a recording to read as one mix
     */
    public static function namedChannels(MeetingRecording $recording): array
    {
        $channels = array_map(
            'intval',
            array_filter(array_keys($recording->channel_map ?? []), static fn (mixed $key): bool => ctype_digit((string) $key)),
        );
        sort($channels);

        return count($channels) >= 2 && max($channels) < self::MAX_CHANNELS ? array_values(array_unique($channels)) : [];
    }

    /**
     * @param list<float> $cuts
     *
     * @return list<array{path: string, offset_ms: int, part: int, channel: ?int}>
     */
    private function cut(
        string $source,
        RecordingContainerEnum $container,
        string $workDir,
        array $cuts,
        ?int $channel = null
    ): array {
        $prefix = $workDir . '/' . ($channel === null ? '' : 'ch' . $channel . '-') . 'part-';
        $result = Process::timeout(1800)->run([
            'ffmpeg', '-y', '-loglevel', 'error',
            ...$container->inputOptions(), '-i', $source,
            '-vn', ...($channel === null ? ['-ac', '1'] : ['-af', 'pan=mono|c0=c' . $channel]),
            '-ar', '16000', '-c:a', 'libopus', '-b:a', '32k',
            '-f', 'segment',
            // With no pause to cut at (or a length ffmpeg could not tell) it falls back to the clock.
            ...($cuts === []
                ? ['-segment_time', (string) self::CHUNK_SECONDS]
                : ['-segment_times', implode(',', array_map(static fn (float $cut): string => number_format($cut, 3, '.', ''), $cuts))]),
            '-reset_timestamps', '1',
            $prefix . '%04d.webm',
        ]);

        if ($result->failed()) {
            throw new ValidationException('The recording could not be read as audio: ' . trim($result->errorOutput()));
        }

        $paths = File::glob($prefix . '*.webm');
        sort($paths);

        return array_map(
            fn (string $path, int $index): array => [
                'path' => $path,
                'offset_ms' => $cuts === []
                    ? $index * self::CHUNK_SECONDS * 1000
                    : (int) round(([0.0, ...$cuts][$index] ?? 0.0) * 1000),
                'part' => $index,
                'channel' => $channel,
            ],
            $paths,
            array_keys($paths),
        );
    }
}
