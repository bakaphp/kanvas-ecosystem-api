<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\HumanResources\Concerns\ResolvesOwnedMeetings;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Retention\Actions\ConfirmMeetingParticipantsNotifiedAction;
use Kanvas\HumanResources\Meetings\Retention\Actions\DeleteMeetingAction;

class MeetingRetentionMutation
{
    use ResolvesOwnedMeetings;

    public function delete(mixed $rootValue, array $request): bool
    {
        return new DeleteMeetingAction($this->ownedMeeting($request['id']))->execute();
    }

    public function confirmParticipantsNotified(mixed $rootValue, array $request): Meeting
    {
        return new ConfirmMeetingParticipantsNotifiedAction(
            $this->ownedMeeting($request['meeting_id']),
            $this->actingContext()->user,
        )->execute();
    }
}
