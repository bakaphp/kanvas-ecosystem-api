<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Notes\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Transcripts\Models\MeetingTranscript;

/**
 * @property int $id
 * @property int $meetings_id
 * @property int $meeting_transcripts_id
 * @property string $headline
 * @property string $overview
 * @property array $key_points
 * @property array $decisions
 * @property array $key_questions
 * @property array $chapters
 * @property string|null $sentiment
 * @property int|null $score
 */
class MeetingInsight extends BaseModel
{
    protected $table = 'meeting_insights';

    protected function casts(): array
    {
        return [
            'key_points' => Json::class,
            'decisions' => Json::class,
            'key_questions' => Json::class,
            'chapters' => Json::class,
            'score' => 'integer',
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

    public function actionItems(): HasMany
    {
        return $this->hasMany(MeetingActionItem::class, 'meetings_id', 'meetings_id')->orderBy('position');
    }
}
