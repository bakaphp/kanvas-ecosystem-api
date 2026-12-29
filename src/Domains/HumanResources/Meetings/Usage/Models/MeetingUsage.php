<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Usage\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Concerns\ListsForMeetingOwnerOnly;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;
use Kanvas\HumanResources\Meetings\Usage\Enums\MeetingUsageKindEnum;

/**
 * One model run of a meeting agent: a chunk of audio transcribed, a set of notes written. The
 * tenant is on the row itself, so what a company spent is still there after the meeting is deleted.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $meetings_id
 * @property int|null $meeting_transcripts_id
 * @property MeetingUsageKindEnum $agent_kind
 * @property string $provider
 * @property string $model
 * @property int|null $input_tokens null when the provider reported no usage
 * @property int|null $output_tokens
 * @property float|null $audio_seconds the audio sent, for a transcript run
 * @property float|null $cost_usd null when the model has no price on record
 * @property Carbon $created_at
 */
class MeetingUsage extends BaseModel
{
    use ListsForMeetingOwnerOnly;

    public const UPDATED_AT = null;

    protected $table = 'meeting_usage';

    protected function casts(): array
    {
        return [
            'agent_kind' => MeetingUsageKindEnum::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'audio_seconds' => 'float',
            'cost_usd' => 'float',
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
}
