<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Retention\Support;

use Illuminate\Support\Facades\Storage;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Retention\Jobs\DeleteMeetingFilesJob;
use RuntimeException;
use Throwable;

/**
 * Where a meeting's bytes are on disk, read from its rows while they still exist so the files can
 * be deleted after the rows are gone.
 */
final class MeetingFiles
{
    /**
     * @param list<array{disk: string, key: string}> $files
     * @param list<array{disk: string, path: string}> $directories
     */
    public function __construct(
        public readonly array $files = [],
        public readonly array $directories = [],
    ) {
    }

    /**
     * The audio, unless it was purged already, and the parts of an upload that was never joined.
     */
    public static function ofMeeting(Meeting $meeting): self
    {
        /** @var MeetingRecording|null $recording */
        $recording = $meeting->recording()->first();
        $files = $recording !== null && $recording->purged_at === null
            ? [['disk' => $recording->storage_disk, 'key' => $recording->storage_key]]
            : [];

        $directories = MeetingRecordingUpload::query()
            ->where('meetings_id', $meeting->getKey())
            ->get()
            ->map(fn (MeetingRecordingUpload $upload): array => self::partsOf($upload))
            ->all();

        return new self($files, array_values($directories));
    }

    public static function ofUpload(MeetingRecordingUpload $upload): self
    {
        return new self(directories: [self::partsOf($upload)]);
    }

    /**
     * @return array{disk: string, path: string}
     */
    private static function partsOf(MeetingRecordingUpload $upload): array
    {
        return ['disk' => $upload->storage_disk, 'path' => $upload->partsPath()];
    }

    public function isEmpty(): bool
    {
        return $this->files === [] && $this->directories === [];
    }

    /**
     * Safe to run again: deleting what is already gone is not a failure, on any disk.
     *
     * @throws RuntimeException when the disk refuses, so the caller knows the bytes may still be there
     */
    public function delete(): void
    {
        foreach ($this->files as $file) {
            $disk = Storage::disk($file['disk']);

            if (! $disk->delete($file['key']) && $disk->exists($file['key'])) {
                throw new RuntimeException('A meeting file could not be deleted from the ' . $file['disk'] . ' disk');
            }
        }

        foreach ($this->directories as $directory) {
            $disk = Storage::disk($directory['disk']);

            if (! $disk->deleteDirectory($directory['path']) && $disk->directoryExists($directory['path'])) {
                throw new RuntimeException('A meeting folder could not be deleted from the ' . $directory['disk'] . ' disk');
            }
        }
    }

    /**
     * For a caller whose rows are already gone: nothing points at these files any more, so a delete
     * the disk refused now is handed to the queue to try again instead of being lost.
     */
    public function deleteOrQueue(): void
    {
        if ($this->isEmpty()) {
            return;
        }

        try {
            $this->delete();
        } catch (Throwable $e) {
            report($e);
            DeleteMeetingFilesJob::dispatch($this->files, $this->directories);
        }
    }
}
