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
        /*
         * An upload in parts nobody completed is deleted, parts and all, once nothing has arrived for
         * this long (kanvas:meeting:purge-stale-uploads).
         */
        'stale_after_hours' => (int) env('MEETING_RECORDING_UPLOAD_STALE_AFTER_HOURS', 48),
    ],

    /*
     * `recording.playback_url`: how long the signed address of the audio works.
     */
    'playback' => [
        'url_ttl_minutes' => (int) env('MEETING_PLAYBACK_URL_TTL_MINUTES', 15),
    ],
];
