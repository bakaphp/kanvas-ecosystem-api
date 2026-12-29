<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Jobs\AssembleMeetingRecordingJob;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Transcripts\Jobs\TranscribeMeetingJob;

class CompleteMeetingRecordingUploadAction
{
    public function __construct(
        protected readonly MeetingRecordingUpload $upload,
        protected readonly int $partsCount,
        protected readonly ?int $durationMs = null,
        protected readonly ?array $channelMap = null,
        protected readonly ?array $transcriptionHints = null,
    ) {
    }

    /**
     * The client says how many parts the recording has; it is complete only when exactly those are
     * here. Joining them is a job: an hour of video is too much work for the request. Asking again
     * is harmless, and for an upload whose join failed it is the way to try the join again.
     */
    public function execute(): MeetingRecordingUpload
    {
        if ($this->partsCount < 1 || $this->partsCount > (int) config('meetings.recording_upload.max_parts')) {
            throw new ValidationException('The number of parts is not valid');
        }

        $upload = DB::connection('hr')->transaction(function (): MeetingRecordingUpload {
            $upload = $this->upload->lockForWrite();

            if ($upload->status === RecordingUploadStatusEnum::COMPLETED) {
                return $upload;
            }

            // Part indexes are unique and never negative, so these two counts say that exactly the
            // parts 0 to N - 1 are here.
            $received = $upload->parts()->count();
            $expected = $upload->parts()->where('part_index', '<', $this->partsCount)->count();

            if ($received !== $this->partsCount || $expected !== $this->partsCount) {
                throw new ValidationException(
                    'The recording is not complete: ' . $expected . ' of ' . $this->partsCount . ' parts arrived'
                    . ($received > $expected ? ', and ' . ($received - $expected) . ' beyond them' : '')
                );
            }

            $upload->status = RecordingUploadStatusEnum::ASSEMBLING;
            $upload->parts_count = $this->partsCount;
            $upload->duration_ms = $this->durationMs ?? $upload->duration_ms;
            $upload->channel_map = $this->channelMap ?? $upload->channel_map;
            $upload->transcription_hints = $this->transcriptionHints ?? $upload->transcription_hints;
            $upload->error_code = null;
            $upload->saveOrFail();

            return $upload;
        });

        if ($upload->status === RecordingUploadStatusEnum::ASSEMBLING) {
            AssembleMeetingRecordingJob::dispatchFor($upload);
        }

        if ($upload->status === RecordingUploadStatusEnum::COMPLETED) {
            TranscribeMeetingJob::dispatchIfNeverTranscribed($upload->meeting);
        }

        return $upload;
    }
}
