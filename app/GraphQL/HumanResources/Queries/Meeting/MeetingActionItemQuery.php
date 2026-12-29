<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Queries\Meeting;

use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;
use Kanvas\NervousSystem\Plan\Models\Plan;

class MeetingActionItemQuery
{
    /**
     * A card belongs to a project the reader of a shared meeting, or a guest with a link, may have
     * nothing to do with: only the meeting's owner is told what an item became.
     */
    public function task(MeetingActionItem $item): ?Plan
    {
        return $item->plan_id !== null && $item->meeting->isOwnedBy(auth()->user())
            ? $item->task
            : null;
    }
}
