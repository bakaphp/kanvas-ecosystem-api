<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryTargetEnum;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Concerns\ListsForMeetingOwnerOnly;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\Social\Messages\Models\Message;

/**
 * One row per meeting and target, and the audit of it: who it went to, whether it arrived, and why not.
 *
 * @property int $id
 * @property int $meetings_id
 * @property MeetingDeliveryTargetEnum $target
 * @property int $target_id 0 when the target is the company itself
 * @property MeetingDeliveryStatusEnum $status
 * @property string|null $reason
 * @property int|null $message_id
 * @property int|null $filesystem_id
 * @property bool $include_transcript
 * @property bool $is_automatic
 * @property Carbon $created_at
 * @property Meeting $meeting
 */
class MeetingDelivery extends BaseModel
{
    use ListsForMeetingOwnerOnly;

    protected $table = 'meeting_deliveries';

    /**
     * Set on the row handed back to a caller who asked for a delivery that already exists. Never
     * stored: the row keeps saying what happened to the one delivery there was.
     */
    public bool $isRepeat = false;

    protected function casts(): array
    {
        return [
            'target' => MeetingDeliveryTargetEnum::class,
            'status' => MeetingDeliveryStatusEnum::class,
            'target_id' => 'integer',
            'message_id' => 'integer',
            'filesystem_id' => 'integer',
            'include_transcript' => 'boolean',
            'is_automatic' => 'boolean',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meetings_id');
    }

    /**
     * On the social connection, so an id and not a foreign key.
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    /**
     * What the caller is told: `duplicate` for a repeat, whatever the stored delivery ended as.
     */
    public function answeredStatus(): string
    {
        return ($this->isRepeat ? MeetingDeliveryStatusEnum::DUPLICATE : $this->status)->value;
    }

    public function conclude(
        MeetingDeliveryStatusEnum $status,
        string $reason,
        ?int $messageId = null,
        ?int $filesystemId = null
    ): self {
        $this->update([
            'status' => $status->value,
            'reason' => $reason,
            'message_id' => $messageId ?? $this->message_id,
            'filesystem_id' => $filesystemId ?? $this->filesystem_id,
        ]);

        return $this;
    }

    public function fail(string $reason): self
    {
        return $this->conclude(MeetingDeliveryStatusEnum::FAILED, $reason);
    }

    /**
     * For a caller that does not know how the delivery ended (a job's `failed()`, a dispatch that
     * threw): one that reached its target stays delivered.
     */
    public function failIfPending(string $reason): void
    {
        self::query()
            ->whereKey($this->getKey())
            ->where('status', MeetingDeliveryStatusEnum::PENDING->value)
            ->update(['status' => MeetingDeliveryStatusEnum::FAILED->value, 'reason' => $reason, 'updated_at' => now()]);
    }
}
