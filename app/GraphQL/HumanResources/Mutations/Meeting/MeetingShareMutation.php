<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\HumanResources\Concerns\ResolvesOwnedMeetings;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Sharing\Actions\SetMeetingVisibilityAction;
use Kanvas\HumanResources\Meetings\Sharing\Actions\ShareMeetingAction;
use Kanvas\HumanResources\Meetings\Sharing\Actions\UnshareMeetingAction;
use Kanvas\HumanResources\Meetings\Sharing\DataTransferObject\MeetingShare as MeetingShareData;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;

class MeetingShareMutation
{
    use ResolvesOwnedMeetings;

    public function setVisibility(mixed $rootValue, array $request): Meeting
    {
        return new SetMeetingVisibilityAction(
            $this->ownedMeeting($request['meeting_id']),
            MeetingVisibilityEnum::from((string) $request['visibility']),
        )->execute();
    }

    public function share(mixed $rootValue, array $request): MeetingShare
    {
        return new ShareMeetingAction(
            MeetingShareData::from($this->ownedMeeting($request['meeting_id']), $request['input']),
        )->execute();
    }

    public function unshare(mixed $rootValue, array $request): bool
    {
        $share = $this->ownedMeeting($request['meeting_id'])
            ->shares()
            ->whereKey((int) $request['share_id'])
            ->first() ?? throw new ModelNotFoundException('No meeting share found with ID ' . $request['share_id']);

        return new UnshareMeetingAction($share)->execute();
    }
}
