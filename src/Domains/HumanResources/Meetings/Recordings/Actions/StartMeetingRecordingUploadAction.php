<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Exceptions\UnsupportedRecordingFormatException;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Retention\Support\MeetingFiles;

class StartMeetingRecordingUploadAction
{
    public function __construct(
        protected readonly Meeting $meeting,
        protected readonly string $mimeType,
    ) {
    }

    /**
     * A meeting has one upload, so asking again answers with the one it has: that is how a client
     * that lost its place finds out which parts already arrived.
     */
    public function execute(): MeetingRecordingUpload
    {
        $discarded = null;

        $upload = DB::connection('hr')->transaction(function () use (&$discarded): MeetingRecordingUpload {
            $meeting = $this->meeting->lockForWrite();
            $existing = MeetingRecordingUpload::query()
                ->where('meetings_id', $meeting->getId())
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $this->isDeadEnd($existing)) {
                $discarded = MeetingFiles::ofUpload($existing);
                $existing->parts()->delete();
                $existing->delete();
                $existing = null;
            }

            if ($existing !== null) {
                return $existing->mime_type === $this->mimeType
                    ? $existing
                    : throw new ValidationException('Meeting ' . $meeting->getId() . ' already has an upload of another type');
            }

            if ($meeting->recording()->exists()) {
                throw new ValidationException('Meeting ' . $meeting->getId() . ' already has a recording');
            }

            $upload = new MeetingRecordingUpload();
            $upload->meetings_id = $meeting->getId();
            $upload->storage_disk = (string) config('filesystems.default');
            $upload->mime_type = $this->mimeType;
            $upload->saveOrFail();

            return $upload;
        });

        // Rows first, files after the commit, as the stale-upload purge does.
        $discarded?->deleteOrQueue();

        return $upload;
    }

    /**
     * An upload nothing can be added to: its file was refused for what it is, whose parts cannot be
     * sent again with other bytes, or it was started under the wrong type and took no part. Starting
     * again replaces it, or the meeting would wait two days for the stale-upload purge.
     */
    protected function isDeadEnd(MeetingRecordingUpload $upload): bool
    {
        if ($upload->status === RecordingUploadStatusEnum::FAILED
            && $upload->error_code === UnsupportedRecordingFormatException::ERROR_CODE) {
            return true;
        }

        return $upload->status === RecordingUploadStatusEnum::OPEN
            && $upload->mime_type !== $this->mimeType
            && ! $upload->parts()->exists();
    }
}
