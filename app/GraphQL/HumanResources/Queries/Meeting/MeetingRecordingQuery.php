<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Queries\Meeting;

use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Services\RecordingPlaybackService;

class MeetingRecordingQuery
{
    /**
     * `MeetingRecording.playback_url`: null unless the person signed in may read the meeting.
     */
    public function playbackUrl(MeetingRecording $recording): ?string
    {
        return new RecordingPlaybackService()->urlForUser($recording, auth()->user());
    }

    /**
     * `SharedMeetingRecording.playback_url`. That type is only reached through `sharedMeeting(token)`,
     * which has already checked the guest's link, so nobody is signed in to ask about.
     */
    public function sharedPlaybackUrl(MeetingRecording $recording): ?string
    {
        return new RecordingPlaybackService()->url($recording);
    }
}
