<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryTargets;
use Kanvas\HumanResources\Meetings\Notes\Models\MeetingActionItem;
use Kanvas\HumanResources\Meetings\Tasks\Actions\ConvertMeetingActionItemToTaskAction;

class MeetingActionItemTaskMutation
{
    use ResolvesActingContext;

    public function convert(mixed $rootValue, array $request): MeetingActionItem
    {
        $ctx = $this->actingContext();
        $input = $request['input'];
        $item = MeetingActionItem::getByIdFromOwner(
            (int) $request['id'],
            $ctx->user,
            $ctx->company,
            $ctx->app
        );
        $project = MeetingDeliveryTargets::project($item->meeting, (int) $input['project_id']);

        return new ConvertMeetingActionItemToTaskAction(
            $item,
            $ctx->user,
            $project,
            isset($input['plan_id']) ? MeetingDeliveryTargets::plan($project, (int) $input['plan_id']) : null,
        )->execute();
    }
}
