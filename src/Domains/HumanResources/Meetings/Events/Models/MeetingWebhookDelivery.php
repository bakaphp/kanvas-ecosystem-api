<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Models;

use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Events\Enums\MeetingWebhookDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;

/**
 * One outgoing webhook call the company is owed, and what became of it. Its uuid is the
 * `delivery_id` the receiver dedupes on.
 *
 * @property int $id
 * @property string $uuid
 * @property int $meetings_id
 * @property int $meeting_transcripts_id
 * @property string $event
 * @property MeetingWebhookDeliveryStatusEnum $status
 * @property int $attempts
 * @property int|null $response_status
 * @property string|null $reason
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 * @property Meeting $meeting
 * @property MeetingTranscript|null $transcript
 */
class MeetingWebhookDelivery extends BaseModel
{
    use UuidTrait;

    protected $table = 'meeting_webhook_deliveries';

    protected function casts(): array
    {
        return [
            'status' => MeetingWebhookDeliveryStatusEnum::class,
            'attempts' => 'integer',
            'response_status' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meetings_id');
    }

    public function transcript(): BelongsTo
    {
        return $this->belongsTo(MeetingTranscript::class, 'meeting_transcripts_id');
    }

    public function conclude(
        MeetingWebhookDeliveryStatusEnum $status,
        ?string $reason = null,
        ?int $responseStatus = null
    ): self {
        $this->update([
            'status' => $status->value,
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'response_status' => $responseStatus,
            'delivered_at' => $status === MeetingWebhookDeliveryStatusEnum::DELIVERED ? now() : null,
        ]);

        return $this;
    }
}
