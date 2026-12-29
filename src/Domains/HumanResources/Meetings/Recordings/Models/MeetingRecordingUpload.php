<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Recordings\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Traits\UuidTrait;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Recordings\Enums\RecordingUploadStatusEnum;

/**
 * A recording that arrives in numbered parts while the meeting is still going, and becomes the
 * meeting's recording once every part is in and they have been joined.
 *
 * @property int $id
 * @property string $uuid
 * @property int $meetings_id
 * @property string $storage_disk
 * @property string $mime_type
 * @property RecordingUploadStatusEnum $status
 * @property int|null $parts_count
 * @property int|null $duration_ms
 * @property array|null $channel_map
 * @property string|null $error_code
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $completed_at
 */
class MeetingRecordingUpload extends BaseModel
{
    use UuidTrait;

    protected $table = 'meeting_recording_uploads';

    protected $attributes = [
        'status' => 'open',
    ];

    protected function casts(): array
    {
        return [
            'status' => RecordingUploadStatusEnum::class,
            'channel_map' => Json::class,
            'transcription_hints' => Json::class,
            'parts_count' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meetings_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(MeetingRecordingUploadPart::class, 'meeting_recording_uploads_id');
    }

    public function partsReceived(): int
    {
        return $this->parts()->count();
    }

    public function sizeBytes(): int
    {
        return (int) $this->parts()->sum('size_bytes');
    }

    /**
     * The parts sit next to where the joined file will go, in a folder of their own.
     */
    /**
     * Completing and storing a part decide on the status, so they read it under a row lock.
     */
    public function lockForWrite(): self
    {
        return self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
    }

    public function partsPath(): string
    {
        $meeting = $this->meeting;

        return 'meetings/' . $meeting->apps_id . '/' . $meeting->companies_id . '/' . $meeting->uuid . '/parts/' . $this->uuid;
    }

    public function partKey(int $index): string
    {
        return $this->partsPath() . '/' . str_pad((string) $index, 8, '0', STR_PAD_LEFT);
    }

    /**
     * An upload is its meeting's, and a meeting is private to its owner.
     */
    public function scopeFromOwner(
        Builder $query,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): Builder {
        return $query->whereHas(
            'meeting',
            fn (Builder $meeting) => $meeting->fromOwner($user, $company, $app)
        );
    }

    public static function getByIdFromOwner(
        mixed $id,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): self {
        return self::query()
            ->whereKey($id)
            ->fromOwner($user, $company, $app)
            ->first() ?? throw new ModelNotFoundException('No recording upload found with ID ' . $id);
    }
}
