<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Kanvas\HumanResources\Meetings\Recordings\Jobs\AssembleMeetingRecordingJob;
use Kanvas\HumanResources\Meetings\Retention\Support\MeetingFiles;

/**
 * The second try at deleting the files of rows that are already gone, when the disk refused the
 * first one in the request. It carries disks and keys only: there is no row left to read them from,
 * and no app to bind.
 */
class DeleteMeetingFilesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200];

    /**
     * @param list<array{disk: string, key: string}> $files
     * @param list<array{disk: string, path: string}> $directories
     */
    public function __construct(
        public readonly array $files,
        public readonly array $directories,
    ) {
        $this->onQueue(AssembleMeetingRecordingJob::QUEUE);
    }

    public function handle(): void
    {
        new MeetingFiles($this->files, $this->directories)->delete();
    }
}
