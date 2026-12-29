<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Actions;

use Kanvas\HumanResources\Meetings\Events\Enums\MeetingStatusChangeEnum;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Throwable;

/**
 * What the outside is told once a meeting's enhanced note is written: the owner's client
 * (`meeting.status`, change `notes_ready`) and the company's webhook (`meeting.completed`).
 *
 * `meeting.completed` waits for the notes and is not sent for a transcript whose notes failed: the
 * report is the body of that webhook, and the transcript finishing is already on the broadcast.
 *
 * TODO: raise both from a ledger event (`meeting.notes.ready`) once meetings emit to the ledger,
 * instead of being called by the notes action.
 */
class AnnounceMeetingNotesReadyAction
{
    public function __construct(
        protected readonly MeetingTranscript $transcript,
    ) {
    }

    /**
     * Never throws: the note is already saved, and a retry of the notes job would pay for it again.
     */
    public function execute(): void
    {
        new AnnounceMeetingStatusAction($this->transcript->meeting, MeetingStatusChangeEnum::NOTES_READY)->execute();

        try {
            new QueueMeetingCompletedWebhookAction($this->transcript)->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
