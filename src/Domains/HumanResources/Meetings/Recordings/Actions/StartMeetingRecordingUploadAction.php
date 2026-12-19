<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;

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
        return DB::connection('hr')->transaction(function (): MeetingRecordingUpload {
            $meeting = $this->meeting->lockForWrite();
            $existing = MeetingRecordingUpload::query()->where('meetings_id', $meeting->getId())->first();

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
    }
}
