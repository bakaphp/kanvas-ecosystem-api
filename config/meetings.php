<?php

declare(strict_types=1);

return [
    /*
     * A recording sent in parts while the meeting is still going (startMeetingRecordingUpload). One
     * part is capped at 16 MB by the schema; these cap the whole recording.
     */
    'recording_upload' => [
        'max_parts' => (int) env('MEETING_RECORDING_UPLOAD_MAX_PARTS', 20000),
        'max_bytes' => (int) env('MEETING_RECORDING_UPLOAD_MAX_BYTES', 8 * 1024 * 1024 * 1024),
    ],
];
