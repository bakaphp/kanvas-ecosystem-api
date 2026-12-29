<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Transcripts\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Transcripts\Enums\MeetingTranscriptStatusEnum;

/**
 * @property int $id
 * @property int $meetings_id
 * @property int $version
 * @property string $provider
 * @property string $model
 * @property string|null $provider_job_id
 * @property MeetingTranscriptStatusEnum $status
 * @property string|null $error_code
 * @property Carbon|null $completed_at
 * @property Meeting $meeting
 */
class MeetingTranscript extends BaseModel
{
    protected $table = 'meeting_transcripts';

    protected function casts(): array
    {
        return [
            'status' => MeetingTranscriptStatusEnum::class,
            'completed_at' => 'datetime',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meetings_id');
    }

    public function speakers(): HasMany
    {
        return $this->hasMany(MeetingTranscriptSpeaker::class, 'meeting_transcripts_id');
    }

    public function segments(): HasMany
    {
        return $this->hasMany(MeetingTranscriptSegment::class, 'meeting_transcripts_id')->orderBy('position');
    }

    public function scopeFromMeetingOwner(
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

    public function scopeFromMeetingVisibleTo(
        Builder $query,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): Builder {
        return $query->whereHas(
            'meeting',
            fn (Builder $meeting) => $meeting->visibleTo($user, $company, $app)
        );
    }

    /**
     * For a read. A write looks the transcript up with `getByIdFromOwner`.
     */
    public static function getByIdVisibleTo(
        mixed $id,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): self {
        return self::query()
            ->whereKey($id)
            ->fromMeetingVisibleTo($user, $company, $app)
            ->first() ?? throw new ModelNotFoundException('No meeting transcript found with ID ' . $id);
    }

    public static function getByIdFromOwner(
        mixed $id,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): self {
        return self::query()
            ->whereKey($id)
            ->fromMeetingOwner($user, $company, $app)
            ->first() ?? throw new ModelNotFoundException('No meeting transcript found with ID ' . $id);
    }

    /**
     * What each speaker is called wherever the transcript is read: the name a person gave, else
     * "Speaker N", the unnamed ones numbered in order of appearance. The provider's own label ("spk:0") says nothing
     * to a reader, and the same label in two chunks of a long recording is two rows, so two numbers.
     * One numbering for the notes, a delivery and an agent's read, so "Speaker 2" is one voice in all.
     *
     * @return array<int, string> by speaker id
     */
    public function speakerNames(): array
    {
        $order = $this->segments()
            ->whereNotNull('meeting_transcript_speakers_id')
            ->groupBy('meeting_transcript_speakers_id')
            ->reorder()
            ->orderByRaw('MIN(position)')
            ->pluck('meeting_transcript_speakers_id');
        $named = $this->speakers()->pluck('display_name', 'id');
        $names = [];
        $unnamed = 0;

        foreach ($order as $speakerId) {
            $names[(int) $speakerId] = $named[$speakerId] ?? 'Speaker ' . ++$unnamed;
        }

        return $names;
    }
}
