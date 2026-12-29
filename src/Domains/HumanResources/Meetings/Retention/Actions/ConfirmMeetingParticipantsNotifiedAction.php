<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Actions;

use Baka\Users\Contracts\UserInterface;
use Kanvas\HumanResources\Meetings\Models\Meeting;

class ConfirmMeetingParticipantsNotifiedAction
{
    /**
     * @param UserInterface $confirmedBy the person acting, taken from the request and never from its input
     */
    public function __construct(
        protected readonly Meeting $meeting,
        protected readonly UserInterface $confirmedBy,
    ) {
    }

    /**
     * Records who said the participants were told they were being recorded, and when. It is a record
     * of something that happened, so the first confirmation stands: a second one, by anybody, changes
     * nothing, and there is no way to clear it. The `whereNull` makes that hold for two requests at once.
     */
    public function execute(): Meeting
    {
        Meeting::query()
            ->whereKey($this->meeting->getKey())
            ->whereNull('participants_notified_at')
            ->update([
                'participants_notified_by' => $this->confirmedBy->getId(),
                'participants_notified_at' => now(),
            ]);

        return $this->meeting->refresh();
    }
}
