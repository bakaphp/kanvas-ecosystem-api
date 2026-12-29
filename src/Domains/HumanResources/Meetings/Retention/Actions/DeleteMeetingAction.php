<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingInsight;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingNote;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUploadPart;
use Kanvas\HumanResources\Meetings\Retention\Support\MeetingFiles;
use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscriptSegment;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscriptSpeaker;

class DeleteMeetingAction
{
    /**
     * @param Meeting $meeting looked up through its owner by the caller: nobody else deletes it
     */
    public function __construct(
        protected readonly Meeting $meeting,
    ) {
    }

    /**
     * Deletes the meeting for good: its rows (recording, upload in parts, transcripts with their
     * speakers and segments, notes, insights, action items, deliveries, shares) and its files (the
     * audio, and the parts of an upload that was never joined). These tables have no soft delete
     * and their foreign keys do not cascade, so the children go first, in one transaction on `hr`.
     *
     * Rows first, files after the commit. The other order could delete the audio and then fail on a
     * row, leaving a meeting that still lists a recording nobody can play or transcribe again. This
     * order can only leave a file no row points at, which nobody can reach (no row, no playback
     * address), and `MeetingFiles::deleteOrQueue()` hands a delete the disk refused to the queue
     * instead of dropping it. So the mutation answers true once the rows are gone.
     *
     * A table added later with a foreign key to `meetings` and no line here makes the delete fail
     * and roll back whole, which is the safe way to find out. Two tables are not named below on
     * purpose: `meeting_webhook_deliveries` goes with the meeting by its own cascading key, and
     * `meeting_usage` has no key and stays, because what a company spent is kept on record.
     *
     * What is NOT undone: a copy that already left. A message posted on a project, a file uploaded
     * to the company's knowledge, a turn an agent already read, a call a webhook or the orchestrator
     * already received all stay where they are; only the delivery row that recorded them goes. No
     * search index holds a meeting today (agents read the live rows), so there is none to clean.
     *
     * A job still running for the meeting (a join of parts, a transcript, the notes) fails on the
     * missing rows; the join deletes the file it had just written when it finds no meeting to attach
     * it to. A playback address already handed out stops at once on this API's route; one signed by
     * the disk itself (S3) stops as soon as the file is deleted.
     */
    public function execute(): bool
    {
        $files = DB::connection('hr')->transaction(function (): MeetingFiles {
            // Attaching a recording and numbering a transcript take the same lock: they finish first
            // and are deleted here, or come after and find no meeting.
            $meeting = $this->meeting->lockForWrite();
            $id = $meeting->getKey();
            $files = MeetingFiles::ofMeeting($meeting);
            $transcripts = MeetingTranscript::query()->where('meetings_id', $id)->pluck('id');
            $uploads = MeetingRecordingUpload::query()->where('meetings_id', $id)->pluck('id');

            // Segments point at speakers, and notes and insights at transcripts.
            MeetingTranscriptSegment::query()->whereIn('meeting_transcripts_id', $transcripts)->delete();
            MeetingTranscriptSpeaker::query()->whereIn('meeting_transcripts_id', $transcripts)->delete();
            MeetingInsight::query()->where('meetings_id', $id)->delete();
            MeetingActionItem::query()->where('meetings_id', $id)->delete();
            MeetingNote::query()->where('meetings_id', $id)->delete();
            MeetingTranscript::query()->where('meetings_id', $id)->delete();
            MeetingDelivery::query()->where('meetings_id', $id)->delete();
            MeetingShare::query()->where('meetings_id', $id)->delete();
            MeetingRecordingUploadPart::query()->whereIn('meeting_recording_uploads_id', $uploads)->delete();
            MeetingRecordingUpload::query()->where('meetings_id', $id)->delete();
            MeetingRecording::query()->where('meetings_id', $id)->delete();
            $meeting->delete();

            return $files;
        });

        $files->deleteOrQueue();

        return true;
    }
}
