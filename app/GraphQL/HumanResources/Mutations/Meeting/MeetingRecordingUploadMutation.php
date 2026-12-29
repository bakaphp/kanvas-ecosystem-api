<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\HumanResources\Concerns\ResolvesOwnedMeetings;
use Kanvas\HumanResources\Meetings\Recordings\Actions\CompleteMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\StartMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\StoreMeetingRecordingUploadPartAction;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Recordings\Support\TranscriptionHints;

class MeetingRecordingUploadMutation
{
    use ResolvesOwnedMeetings;

    public function start(mixed $rootValue, array $request): MeetingRecordingUpload
    {
        return new StartMeetingRecordingUploadAction(
            $this->ownedMeeting($request['meeting_id']),
            (string) $request['mime_type'],
        )->execute();
    }

    public function part(mixed $rootValue, array $request): MeetingRecordingUpload
    {
        $upload = $this->ownedUpload($request['upload_id']);

        new StoreMeetingRecordingUploadPartAction(
            $upload,
            (int) $request['index'],
            $request['file'],
            (string) $request['sha256'],
        )->execute();

        return $upload;
    }

    public function complete(mixed $rootValue, array $request): MeetingRecordingUpload
    {
        $input = $request['input'];

        return new CompleteMeetingRecordingUploadAction(
            $this->ownedUpload($request['upload_id']),
            (int) $input['parts'],
            isset($input['duration_ms']) ? (int) $input['duration_ms'] : null,
            $input['channel_map'] ?? null,
            TranscriptionHints::fromInput($input),
        )->execute();
    }

    protected function ownedUpload(mixed $id): MeetingRecordingUpload
    {
        $ctx = $this->actingContext();

        return MeetingRecordingUpload::getByIdFromOwner(
            (int) $id,
            $ctx->user,
            $ctx->company,
            $ctx->app
        );
    }
}
