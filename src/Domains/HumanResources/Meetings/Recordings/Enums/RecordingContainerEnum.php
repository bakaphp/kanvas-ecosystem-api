<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Enums;

/**
 * The containers a recording may be, each with the one ffmpeg demuxer allowed to open it. The value is
 * also the extension of the stored file.
 */
enum RecordingContainerEnum: string
{
    case WEBM = 'webm';
    // MP4, M4A and MOV are one container family: what Zoom and Teams export.
    case MP4 = 'mp4';
    case MP3 = 'mp3';
    case WAV = 'wav';
    case OGG = 'ogg';

    public function demuxer(): string
    {
        return match ($this) {
            self::WEBM => 'matroska',
            self::MP4 => 'mov',
            self::MP3 => 'mp3',
            self::WAV => 'wav',
            self::OGG => 'ogg',
        };
    }

    /**
     * What goes before `-i` for a file somebody uploaded: only this demuxer, only the `file`
     * protocol. A QuickTime file can point its tracks at other files ("reference movie"); both
     * switches are off by default in ffmpeg and are named here so a changed default cannot open them.
     *
     * @return list<string>
     */
    public function inputOptions(): array
    {
        return [
            '-protocol_whitelist', 'file',
            '-f', $this->demuxer(),
            ...($this === self::MP4 ? ['-enable_drefs', '0', '-use_absolute_path', '0'] : []),
        ];
    }

    /**
     * @return list<string>
     */
    public function mimeTypes(): array
    {
        return match ($this) {
            self::WEBM => ['audio/webm', 'video/webm'],
            self::MP4 => ['audio/mp4', 'video/mp4', 'audio/x-m4a'],
            self::MP3 => ['audio/mpeg'],
            self::WAV => ['audio/wav', 'audio/x-wav'],
            self::OGG => ['audio/ogg'],
        };
    }

    public static function fromMimeType(string $mimeType): ?self
    {
        return array_find(
            self::cases(),
            static fn (self $container): bool => in_array(strtolower($mimeType), $container->mimeTypes(), true)
        );
    }

    /**
     * By magic bytes alone: enough to refuse a file early, not enough to trust it (see
     * `RecordingContainerDetector`).
     */
    public static function fromLeadingBytes(string $head): ?self
    {
        return match (true) {
            str_starts_with($head, "\x1A\x45\xDF\xA3") => self::WEBM,
            substr($head, 4, 4) === 'ftyp' => self::MP4,
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => self::WAV,
            str_starts_with($head, 'OggS') => self::OGG,
            str_starts_with($head, 'ID3') || self::startsWithMpegAudioFrame($head) => self::MP3,
            default => null,
        };
    }

    /**
     * Eleven sync bits, then a layer that is not the reserved one: layer bits `00` are an AAC (ADTS)
     * stream, which shares the sync word and is not accepted.
     */
    private static function startsWithMpegAudioFrame(string $head): bool
    {
        return strlen($head) >= 2
            && $head[0] === "\xFF"
            && (ord($head[1]) & 0xE0) === 0xE0
            && (ord($head[1]) & 0x06) !== 0x00;
    }
}
