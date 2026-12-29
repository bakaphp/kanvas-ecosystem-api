<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Actions;

use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Retention\Support\MeetingFiles;

class PurgeMeetingRecordingAction
{
    public function __construct(
        protected readonly MeetingRecording $recording,
    ) {
    }

    /**
     * Deletes the audio file and stamps `purged_at`. The row stays, with its size, hash and length,
     * and so do the transcript and the notes: from here on the meeting cannot be played back or
     * transcribed again, and both say so (`playback_url` is null, `TranscribeMeetingAction` refuses).
     *
     * File first, stamp second. A failure in between leaves a row that is not marked while its file
     * is gone, which the next run repairs by itself: deleting a missing file is not an error, so it
     * goes on to the stamp. Stamping first could mark as purged an audio that is still on the disk.
     *
     * @return bool false when it was purged before
     */
    public function execute(): bool
    {
        if ($this->recording->purged_at !== null) {
            return false;
        }

        new MeetingFiles([[
            'disk' => $this->recording->storage_disk,
            'key' => $this->recording->storage_key,
        ]])->delete();

        $stamped = MeetingRecording::query()
            ->whereKey($this->recording->getKey())
            ->whereNull('purged_at')
            ->update(['purged_at' => now()]);

        $this->recording->refresh();

        return $stamped > 0;
    }
}
