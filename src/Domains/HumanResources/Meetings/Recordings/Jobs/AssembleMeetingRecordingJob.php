<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AssembleMeetingRecordingUploadAction;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Exceptions\UnsupportedRecordingFormatException;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Throwable;

class AssembleMeetingRecordingJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string QUEUE = 'meeting-recordings';

    private const int BUSY_RETRY_SECONDS = 120;

    public int $tries = 3;

    public int $timeout = 3600;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly MeetingRecordingUpload $upload,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->upload->meeting->app);

        // Another worker holds the join, or died holding it: come back instead of ending as done.
        try {
            $recording = new AssembleMeetingRecordingUploadAction($this->upload)->execute();
        } catch (UnsupportedRecordingFormatException $e) {
            // The same bytes are refused every time: no retry.
            $this->fail($e);

            return;
        }

        if ($recording === null) {
            $this->release(self::BUSY_RETRY_SECONDS);
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->upload->getId();
    }

    /**
     * The parts are kept, so the client's next `completeMeetingRecordingUpload` tries the join again.
     */
    public function failed(?Throwable $exception): void
    {
        MeetingRecordingUpload::query()
            ->whereKey($this->upload->getKey())
            ->where('status', RecordingUploadStatusEnum::ASSEMBLING->value)
            ->update([
                'status' => RecordingUploadStatusEnum::FAILED->value,
                'error_code' => AssembleMeetingRecordingUploadAction::ERROR_ASSEMBLY_FAILED,
                'updated_at' => now(),
            ]);
    }

    /**
     * On the `sync` connection (local) a plain dispatch would join the file inside the request.
     */
    public static function dispatchFor(MeetingRecordingUpload $upload): void
    {
        $pending = self::dispatch($upload);

        if (config('queue.default') === 'sync') {
            $pending->afterResponse();
        }
    }
}
