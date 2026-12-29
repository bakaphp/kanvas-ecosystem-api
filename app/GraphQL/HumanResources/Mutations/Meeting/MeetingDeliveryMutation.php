<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\HumanResources\Concerns\ResolvesOwnedMeetings;
use Kanvas\HumanResources\Meetings\Deliveries\Actions\DeliverMeetingAction;
use Kanvas\HumanResources\Meetings\Deliveries\DataTransferObject\MeetingDelivery as MeetingDeliveryData;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;

class MeetingDeliveryMutation
{
    use ResolvesOwnedMeetings;

    public function deliver(mixed $rootValue, array $request): MeetingDelivery
    {
        return new DeliverMeetingAction(
            MeetingDeliveryData::from($this->ownedMeeting($request['meeting_id']), $request['input']),
        )->execute();
    }
}
