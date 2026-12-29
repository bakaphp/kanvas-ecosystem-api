<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * For the children of a meeting a reader must not see (where it was delivered, who it is shared
 * with). A GraphQL relation field names this scope, so it lists them for the meeting's owner and
 * comes back empty for anybody the meeting is only shared with, and for a request with nobody
 * signed in.
 */
trait ListsForMeetingOwnerOnly
{
    public function scopeForMeetingOwner(Builder $query): Builder
    {
        $viewerId = auth()->id();

        return $viewerId === null
            ? $query->whereRaw('1 = 0')
            : $query->whereHas('meeting', fn (Builder $meeting) => $meeting->where('meetings.users_id', $viewerId));
    }
}
