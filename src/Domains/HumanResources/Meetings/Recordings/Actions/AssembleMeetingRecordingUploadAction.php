<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Actions;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingContainerEnum;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Exceptions\UnsupportedRecordingFormatException;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecording;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUploadPart;
use Kanvas\HumanResources\Meetings\Recordings\Services\RecordingContainerDetector;
use Kanvas\HumanResources\Meetings\Transcripts\Jobs\TranscribeMeetingJob;
use RuntimeException;
use Throwable;

class AssembleMeetingRecordingUploadAction
{
    public const string ERROR_ASSEMBLY_FAILED = 'assembly_failed';

    private const int LOCK_SECONDS = 3600;

    public function __construct(
        protected readonly MeetingRecordingUpload $upload,
    ) {
    }

    /**
     * Joins the parts, in order, into one file on the same disk and makes it the meeting's recording.
     * Everything is streamed: no part and no file is ever whole in memory. The parts are deleted only
     * after the recording row points at the joined file. Null means another worker holds the join.
     */
    public function execute(): ?MeetingRecording
    {
        $lock = Cache::lock('meeting-recording-assemble:' . $this->upload->getId(), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            $this->upload->refresh();

            if ($this->upload->status === RecordingUploadStatusEnum::COMPLETED) {
                TranscribeMeetingJob::dispatchIfNeverTranscribed($this->upload->meeting);

                return $this->upload->meeting->recording()->first();
            }

            if ($this->upload->status !== RecordingUploadStatusEnum::ASSEMBLING) {
                throw new ValidationException('This recording upload was not completed by its client');
            }

            return $this->assemble();
        } finally {
            $lock->release();
        }
    }

    protected function assemble(): MeetingRecording
    {
        $disk = Storage::disk($this->upload->storage_disk);
        $meeting = $this->upload->meeting;
        $joined = tmpfile();
        $hash = hash_init('sha256');
        $size = 0;

        try {
            /** @var MeetingRecordingUploadPart $part */
            foreach ($this->parts()->cursor() as $part) {
                $stream = $disk->readStream($this->upload->partKey($part->part_index));

                if (! is_resource($stream)) {
                    throw new RuntimeException('Part ' . $part->part_index . ' is missing from storage');
                }

                $copied = 0;
                $partHash = hash_init('sha256');

                while (! feof($stream)) {
                    $bytes = (string) fread($stream, 1048576);
                    hash_update($hash, $bytes);
                    hash_update($partHash, $bytes);
                    fwrite($joined, $bytes);
                    $copied += strlen($bytes);
                }

                fclose($stream);

                if ($copied !== $part->size_bytes || hash_final($partHash) !== $part->sha256) {
                    throw new RuntimeException('Part ' . $part->part_index . ' changed in storage');
                }

                $size += $copied;
            }

            $sha256 = hash_final($hash);
            fflush($joined);
            $container = $this->containerOf(stream_get_meta_data($joined)['uri']);
            $storageKey = 'meetings/' . $meeting->apps_id . '/' . $meeting->companies_id . '/' . $meeting->uuid
                . '/' . $sha256 . '.' . $container->value;

            rewind($joined);

            if (! $disk->writeStream($storageKey, $joined)) {
                throw new RuntimeException('The joined recording could not be stored');
            }
        } finally {
            if (is_resource($joined)) {
                fclose($joined);
            }
        }

        try {
            $recording = new AttachMeetingRecordingAction(
                MeetingRecordingData::from($meeting, [
                    'storage_disk' => $this->upload->storage_disk,
                    'storage_key' => $storageKey,
                    'mime_type' => $this->upload->mime_type,
                    'size_bytes' => $size,
                    'sha256' => $sha256,
                    'duration_ms' => $this->upload->duration_ms,
                    'channel_map' => $this->upload->channel_map,
                    'transcription_hints' => $this->upload->transcription_hints,
                    'container' => $container,
                ]),
            )->execute();
        } catch (Throwable $e) {
            // The meeting got another recording meanwhile: the joined file belongs to no row.
            if (! $meeting->recording()->where('storage_key', $storageKey)->exists()) {
                $disk->delete($storageKey);
            }

            throw $e;
        }

        $this->upload->status = RecordingUploadStatusEnum::COMPLETED;
        $this->upload->completed_at = now();
        $this->upload->saveOrFail();

        $disk->deleteDirectory($this->upload->partsPath());

        if ($recording->wasRecentlyCreated) {
            TranscribeMeetingJob::dispatchFor($meeting);
        }

        return $recording;
    }

    /**
     * A file that is not a recording is not going to become one: the upload fails here with its own
     * code, before anything is stored as the meeting's recording or queued for a transcript.
     */
    protected function containerOf(string $path): RecordingContainerEnum
    {
        try {
            return new RecordingContainerDetector()->detect($path, $this->upload->mime_type);
        } catch (UnsupportedRecordingFormatException $e) {
            $this->upload->status = RecordingUploadStatusEnum::FAILED;
            $this->upload->error_code = UnsupportedRecordingFormatException::ERROR_CODE;
            $this->upload->saveOrFail();

            throw $e;
        }
    }

    /**
     * Only the parts the client completed with: one that slipped in afterwards is not in the file.
     *
     * @return HasMany<MeetingRecordingUploadPart, MeetingRecordingUpload>
     */
    protected function parts(): HasMany
    {
        return $this->upload->parts()
            ->where('part_index', '<', (int) $this->upload->parts_count)
            ->orderBy('part_index');
    }
}
