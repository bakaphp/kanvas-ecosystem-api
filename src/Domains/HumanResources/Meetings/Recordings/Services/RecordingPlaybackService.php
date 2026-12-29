<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Services;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingContainerEnum;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;

class RecordingPlaybackService
{
    public const string ROUTE_NAME = 'meetings.recording.playback';

    private const int DEFAULT_TTL_MINUTES = 15;

    /**
     * The address a member of the meeting's company plays the audio from, or null when they may not
     * read the meeting. Asked again here, whatever the parent field already checked: a recording is
     * reached through a meeting in more than one way, and this is the one field that hands the audio
     * out, so it does not lean on every path to it staying scoped.
     *
     * The meeting's own company is what counts, not the request's.
     */
    public function urlForUser(MeetingRecording $recording, ?UserInterface $user): ?string
    {
        if ($user === null || $recording->purged_at !== null) {
            return null;
        }

        /** @var Meeting|null $meeting */
        $meeting = Meeting::query()->find($recording->meetings_id);

        if ($meeting === null) {
            return null;
        }

        $isReadable = $meeting->isOwnedBy($user) || Meeting::query()
            ->whereKey($meeting->getKey())
            ->visibleTo($user, $meeting->company, $meeting->app)
            ->exists();

        return $isReadable ? $this->url($recording) : null;
    }

    /**
     * A short-lived address of the audio, for whoever the caller has already let read the meeting
     * (a guest's link token, checked by `GetMeetingByShareTokenAction`). Null for a purged recording.
     *
     * A disk that signs its own addresses (S3) serves the file itself, byte ranges included. Any
     * other disk goes through the signed route of this API, which needs no session and no header:
     * the signature is the credential, which is what lets an `<audio>` element use it.
     *
     * The address works until it expires, even if the meeting is unshared or made private meanwhile:
     * nothing is looked up again but the recording itself. A purged or deleted one stops at once on
     * the route, and at the disk as soon as the file is gone.
     */
    public function url(MeetingRecording $recording): ?string
    {
        if ($recording->purged_at !== null) {
            return null;
        }

        $expiresAt = now()->addMinutes(self::ttlMinutes());
        $disk = Storage::disk($recording->storage_disk);

        if (! $disk instanceof LocalFilesystemAdapter && $disk->providesTemporaryUrls()) {
            return $disk->temporaryUrl($recording->storage_key, $expiresAt, [
                'ResponseContentType' => self::contentType($recording),
                'ResponseContentDisposition' => 'inline',
            ]);
        }

        return $this->signedRouteUrl($recording, $expiresAt);
    }

    /**
     * Signed on the path alone and validated the same way (`signed:relative`), so a proxy that
     * changes the scheme or the host on the way in does not break the signature.
     */
    protected function signedRouteUrl(MeetingRecording $recording, Carbon $expiresAt): string
    {
        return URL::to(URL::temporarySignedRoute(
            self::ROUTE_NAME,
            $expiresAt,
            ['recording' => $recording->getKey()],
            absolute: false
        ));
    }

    public static function ttlMinutes(): int
    {
        $minutes = (int) config('meetings.playback.url_ttl_minutes', self::DEFAULT_TTL_MINUTES);

        return $minutes > 0 ? $minutes : self::DEFAULT_TTL_MINUTES;
    }

    /**
     * `mime_type` is the client's word, so it is sent back only when it is one of the types of the
     * container the server found in the bytes; otherwise the container's own type is.
     */
    public static function contentType(MeetingRecording $recording): string
    {
        $container = $recording->container ?? RecordingContainerEnum::WEBM;
        $mimeType = strtolower((string) $recording->mime_type);

        return in_array($mimeType, $container->mimeTypes(), true) ? $mimeType : $container->mimeTypes()[0];
    }
}
