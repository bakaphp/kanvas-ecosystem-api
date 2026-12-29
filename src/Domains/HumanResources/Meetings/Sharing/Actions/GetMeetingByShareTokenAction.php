<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Actions;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;

class GetMeetingByShareTokenAction
{
    public function __construct(
        protected AppInterface $app,
        protected string $token,
    ) {
    }

    /**
     * The one meeting a guest's link opens. A token that is wrong, revoked, expired, of another app
     * or of a meeting that went private all answer the same, so nothing can be told apart from outside.
     */
    public function execute(): Meeting
    {
        $share = $this->token === '' ? null : MeetingShare::query()
            ->where('token_hash', MeetingShare::hashToken($this->token))
            ->whereNull('users_id')
            ->active()
            ->whereHas(
                'meeting',
                fn (Builder $meeting) => $meeting
                    ->fromApp($this->app)
                    ->where('meetings.visibility', '!=', MeetingVisibilityEnum::PRIVATE->value)
            )
            ->first();

        return $share?->meeting ?? throw new ModelNotFoundException('No shared meeting found');
    }
}
