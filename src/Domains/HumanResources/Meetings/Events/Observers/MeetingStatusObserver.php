<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Observers;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Kanvas\HumanResources\Meetings\Events\Actions\AnnounceMeetingStatusAction;
use Kanvas\HumanResources\Meetings\Models\Meeting;

/**
 * The status is written by the upload, the transcript and its late answers: announcing it here, on
 * the row, covers every writer there is and the next one. After the commit, so a client that reads
 * the meeting on the event finds the status the event names.
 */
class MeetingStatusObserver implements ShouldHandleEventsAfterCommit
{
    public function updated(Meeting $meeting): void
    {
        if ($meeting->wasChanged('status')) {
            new AnnounceMeetingStatusAction($meeting)->execute();
        }
    }
}
