<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUpload;
use Kanvas\HumanResources\Meetings\Recordings\Models\MeetingRecordingUploadPart;
use Kanvas\HumanResources\Meetings\Recordings\Services\RecordingContainerDetector;

class StoreMeetingRecordingUploadPartAction
{
    public function __construct(
        protected readonly MeetingRecordingUpload $upload,
        protected readonly int $index,
        protected readonly UploadedFile $file,
        protected readonly string $sha256,
    ) {
    }

    /**
     * Parts may arrive in any order and more than once. The same bytes for an index already stored
     * are a retry; other bytes for it are refused, since the joined file would depend on who won.
     * An upload whose join failed takes parts again: sending a part once more puts its file back.
     */
    public function execute(): MeetingRecordingUploadPart
    {
        if (! in_array($this->upload->status, [RecordingUploadStatusEnum::OPEN, RecordingUploadStatusEnum::FAILED], true)) {
            throw new ValidationException('This recording upload no longer takes parts');
        }

        if ($this->file->getSize() === 0) {
            throw new ValidationException('A part cannot be empty');
        }

        $sha256 = strtolower($this->sha256);

        if (hash_file('sha256', $this->file->getRealPath()) !== $sha256) {
            throw new ValidationException('The uploaded part does not match its sha256');
        }

        $existing = $this->part();

        if ($existing !== null) {
            $this->sameOrRefuse($existing, $sha256);
            $this->restore();

            return $existing;
        }

        if ($this->index >= (int) config('meetings.recording_upload.max_parts')) {
            throw new ValidationException('This recording has too many parts');
        }

        if ($this->upload->sizeBytes() + $this->file->getSize() > (int) config('meetings.recording_upload.max_bytes')) {
            throw new ValidationException('This recording is larger than the limit');
        }

        // The first part opens the file: one that is not the recording its upload said is refused
        // now, not after every other part has been sent. The joined file is checked whole later.
        if ($this->index === 0) {
            new RecordingContainerDetector()->sniff(
                (string) file_get_contents($this->file->getRealPath(), length: RecordingContainerDetector::HEAD_BYTES),
                $this->upload->mime_type
            );
        }

        // The row first: the unique index picks one winner per part, and only the winner writes the
        // file, so the bytes on disk are always the ones whose sha256 the row holds.
        try {
            $part = MeetingRecordingUploadPart::query()->create([
                'meeting_recording_uploads_id' => $this->upload->getId(),
                'part_index' => $this->index,
                'size_bytes' => $this->file->getSize(),
                'sha256' => $sha256,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->sameOrRefuse($this->part(), $sha256);
        }

        if (! $this->store()) {
            $part->delete();

            throw new ValidationException('The part could not be stored');
        }

        return $part;
    }

    protected function store(): bool
    {
        $key = $this->upload->partKey($this->index);

        return Storage::disk($this->upload->storage_disk)->putFileAs(dirname($key), $this->file, basename($key)) !== false;
    }

    /**
     * A retry of a part that is already here. Its file is written again when it is gone, or when the
     * join failed and the copy in storage may be the reason.
     */
    protected function restore(): void
    {
        $missing = ! Storage::disk($this->upload->storage_disk)->exists($this->upload->partKey($this->index));

        if (($missing || $this->upload->status === RecordingUploadStatusEnum::FAILED) && ! $this->store()) {
            throw new ValidationException('The part could not be stored');
        }
    }

    protected function part(): ?MeetingRecordingUploadPart
    {
        return $this->upload->parts()->where('part_index', $this->index)->first();
    }

    protected function sameOrRefuse(MeetingRecordingUploadPart $part, string $sha256): MeetingRecordingUploadPart
    {
        return $part->sha256 === $sha256
            ? $part
            : throw new ValidationException('Part ' . $this->index . ' was already uploaded with other content');
    }
}
