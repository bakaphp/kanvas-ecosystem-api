<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Actions;

use Kanvas\HumanResources\Meetings\Events\Enums\MeetingStatusChangeEnum;
use Kanvas\HumanResources\Meetings\Events\MeetingStatusEvent;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Throwable;

class AnnounceMeetingStatusAction
{
    public function __construct(
        protected readonly Meeting $meeting,
        protected readonly MeetingStatusChangeEnum $change = MeetingStatusChangeEnum::STATUS,
    ) {
    }

    /**
     * Never throws: a broadcaster that is down must not fail an upload, a transcript or a note. The
     * client that missed the event still has the meeting to read.
     */
    public function execute(): void
    {
        try {
            event(new MeetingStatusEvent($this->meeting, $this->change));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
