<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\HumanResources\Concerns\ResolvesOwnedMeetings;
use Kanvas\HumanResources\Meetings\Actions\CreateMeetingAction;
use Kanvas\HumanResources\Meetings\Actions\UpdateMeetingAction;
use Kanvas\HumanResources\Meetings\DataTransferObject\Meeting as MeetingData;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Actions\UploadMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Retention\Actions\ConfirmMeetingParticipantsNotifiedAction;

class MeetingMutation
{
    use ResolvesOwnedMeetings;

    public function create(mixed $rootValue, array $request): Meeting
    {
        $ctx = $this->actingContext();

        $meeting = new CreateMeetingAction(
            MeetingData::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
        )->execute();

        return $this->confirmParticipantsNotified($meeting, $request['input']);
    }

    public function update(mixed $rootValue, array $request): Meeting
    {
        $meeting = $this->ownedMeeting($request['id']);

        $meeting = new UpdateMeetingAction(
            $meeting,
            MeetingData::forUpdate($meeting, $request['input']),
        )->execute();

        return $this->confirmParticipantsNotified($meeting, $request['input']);
    }

    /**
     * `participants_notified: true` on create or update is the person acting saying so. Anything
     * else records nothing, so a later update never clears a confirmation.
     */
    protected function confirmParticipantsNotified(Meeting $meeting, array $input): Meeting
    {
        if (($input['participants_notified'] ?? false) !== true) {
            return $meeting;
        }

        return new ConfirmMeetingParticipantsNotifiedAction($meeting, $this->actingContext()->user)->execute();
    }

    public function uploadRecording(mixed $rootValue, array $request): MeetingRecording
    {
        return new UploadMeetingRecordingAction(
            $this->ownedMeeting($request['meeting_id']),
            $request['file'],
            $request['input'],
        )->execute();
    }
}
