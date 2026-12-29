<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUploadPart;
use Kanvas\HumanResources\Meetings\Retention\Support\MeetingFiles;
use Throwable;

class PurgeStaleMeetingRecordingUploadsAction
{
    private const int DEFAULT_STALE_AFTER_HOURS = 48;

    private const int CHUNK = 100;

    /**
     * @param int|null $staleAfterHours null takes `meetings.recording_upload.stale_after_hours`
     */
    public function __construct(
        protected readonly ?int $staleAfterHours = null,
    ) {
    }

    /**
     * Deletes the uploads in parts that were started and never completed: the upload row, its part
     * rows and their files. Stale means still taking parts (`open`, or `failed`, which takes parts
     * again) with nothing arriving since the cutoff, neither a change to the upload nor a part.
     *
     * Never one that is being joined (`assembling`) or was joined (`completed`): the first still
     * needs its parts and the second is the record of how the meeting got its recording.
     *
     * The meeting is left as it is, without a recording, and can start a new upload: the one upload
     * a meeting may have is gone.
     *
     * @return int how many uploads were deleted
     */
    public function execute(): int
    {
        $cutoff = now()->subHours($this->hours());
        $purged = 0;

        $this->stale($cutoff)->chunkById(self::CHUNK, function (Collection $uploads) use ($cutoff, &$purged): void {
            foreach ($uploads as $upload) {
                try {
                    $purged += (int) $this->purge($upload, $cutoff);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });

        return $purged;
    }

    /**
     * Rows first, files after, as `DeleteMeetingAction` does and for the same reason. Storing a part
     * and completing both lock the upload row, so the check is made again under that lock: a part
     * that arrived, or a complete, since the list was read keeps the upload.
     */
    protected function purge(MeetingRecordingUpload $upload, Carbon $cutoff): bool
    {
        $files = DB::connection('hr')->transaction(function () use ($upload, $cutoff): ?MeetingFiles {
            /** @var MeetingRecordingUpload|null $locked */
            $locked = $this->stale($cutoff)->whereKey($upload->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return null;
            }

            $files = MeetingFiles::ofUpload($locked);
            MeetingRecordingUploadPart::query()->where('meeting_recording_uploads_id', $locked->getKey())->delete();
            $locked->delete();

            return $files;
        });

        $files?->deleteOrQueue();

        return $files !== null;
    }

    /**
     * @return Builder<MeetingRecordingUpload>
     */
    protected function stale(Carbon $cutoff): Builder
    {
        return MeetingRecordingUpload::query()
            ->whereIn('status', [RecordingUploadStatusEnum::OPEN->value, RecordingUploadStatusEnum::FAILED->value])
            ->where('updated_at', '<', $cutoff)
            ->whereDoesntHave('parts', fn (Builder $parts) => $parts->where('created_at', '>=', $cutoff));
    }

    protected function hours(): int
    {
        $hours = $this->staleAfterHours
            ?? (int) config('meetings.recording_upload.stale_after_hours', self::DEFAULT_STALE_AFTER_HOURS);

        return $hours > 0 ? $hours : self::DEFAULT_STALE_AFTER_HOURS;
    }
}
