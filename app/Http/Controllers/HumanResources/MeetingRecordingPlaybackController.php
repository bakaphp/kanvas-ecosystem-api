<?php

declare(strict_types=1);

namespace App\Http\Controllers\HumanResources;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Storage;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Services\RecordingPlaybackService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Plays a meeting recording back from a disk that cannot sign its own addresses (local). The route
 * is signed and short-lived (`RecordingPlaybackService::url()`): the signature is the only
 * credential, so there is no session, no app key and no tenant lookup here. Who may be handed the
 * address was decided when it was made.
 *
 * Byte ranges are answered by hand and streamed. `BinaryFileResponse` knows ranges, but Octane on
 * Swoole sends such a response with `sendfile()` of the whole file under the 206 headers, and it only
 * takes a local path anyway.
 */
class MeetingRecordingPlaybackController extends BaseController
{
    private const int CHUNK_BYTES = 262144;

    public function __invoke(Request $request, int $recording): Response
    {
        /** @var MeetingRecording|null $row */
        $row = MeetingRecording::query()->find($recording);

        if ($row === null || $row->purged_at !== null) {
            abort(404);
        }

        $disk = Storage::disk($row->storage_disk);

        if (! $disk->exists($row->storage_key)) {
            abort(404);
        }

        $size = $disk->size($row->storage_key);
        $headers = [
            'Content-Type' => RecordingPlaybackService::contentType($row),
            'Content-Disposition' => 'inline',
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        $range = self::range($request->headers->get('Range'), $size);

        if ($range === false) {
            return response('', 416, [...$headers, 'Content-Range' => 'bytes */' . $size]);
        }

        [$start, $end] = $range ?? [0, max($size - 1, 0)];
        $length = $size === 0 ? 0 : $end - $start + 1;

        return new StreamedResponse(
            fn () => self::send($disk, $row->storage_key, $start, $length),
            $range === null ? 200 : 206,
            [
                ...$headers,
                'Content-Length' => (string) $length,
                ...($range === null ? [] : ['Content-Range' => 'bytes ' . $start . '-' . $end . '/' . $size]),
            ]
        );
    }

    /**
     * One range, as a player asks: `bytes=a-b`, `bytes=a-` or `bytes=-n` (the last n bytes).
     *
     * @return array{int, int}|false|null null for no usable Range header (the whole file is sent, as
     *                                    the RFC allows for a set of ranges too), false for one that
     *                                    starts past the end
     */
    private static function range(?string $header, int $size): array|false|null
    {
        if ($header === null || preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $found) !== 1) {
            return null;
        }

        [, $from, $to] = $found;

        if ($from === '' && $to === '') {
            return null;
        }

        if ($from === '') {
            $suffix = (int) $to;

            return $suffix === 0 || $size === 0 ? false : [max($size - $suffix, 0), $size - 1];
        }

        $start = (int) $from;
        $end = $to === '' ? $size - 1 : min((int) $to, $size - 1);

        return $start >= $size || $end < $start ? false : [$start, $end];
    }

    /**
     * A stream that cannot seek (a remote disk without signed addresses) is read up to the start.
     */
    private static function send(
        Filesystem $disk,
        string $key,
        int $start,
        int $length
    ): void {
        $stream = $disk->readStream($key);

        if (! is_resource($stream)) {
            return;
        }

        try {
            if ($start > 0 && fseek($stream, $start) !== 0) {
                self::skip($stream, $start);
            }

            while ($length > 0 && ! feof($stream)) {
                $bytes = fread($stream, min(self::CHUNK_BYTES, $length));

                if ($bytes === false || $bytes === '') {
                    break;
                }

                echo $bytes;
                flush();
                $length -= strlen($bytes);
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     */
    private static function skip($stream, int $bytes): void
    {
        while ($bytes > 0 && ! feof($stream)) {
            $read = fread($stream, min(self::CHUNK_BYTES, $bytes));

            if ($read === false || $read === '') {
                return;
            }

            $bytes -= strlen($read);
        }
    }
}
