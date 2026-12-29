<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;

class SetMeetingVisibilityAction
{
    public function __construct(
        protected Meeting $meeting,
        protected MeetingVisibilityEnum $visibility,
    ) {
    }

    /**
     * Going private takes every share away, guest links included: left in place they would open the
     * meeting again, unasked, the day it is shared with somebody else.
     */
    public function execute(): Meeting
    {
        return DB::connection('hr')->transaction(function (): Meeting {
            $meeting = $this->meeting->lockForWrite();
            $meeting->visibility = $this->visibility;
            $meeting->saveOrFail();

            if ($this->visibility === MeetingVisibilityEnum::PRIVATE) {
                $meeting->shares()->delete();
            }

            return $meeting;
        });
    }
}
