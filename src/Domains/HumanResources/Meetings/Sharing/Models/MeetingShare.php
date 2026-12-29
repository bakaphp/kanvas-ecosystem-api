<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Concerns\ListsForMeetingOwnerOnly;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\Users\Models\Users;

/**
 * Read access to one meeting for one person: a member of the meeting's company (`users_id`), or a
 * guest who is not a user and reads through a link (`email` + `token_hash`).
 *
 * @property int $id
 * @property int $meetings_id
 * @property int|null $users_id
 * @property string|null $email
 * @property int $shared_by_users_id
 * @property string|null $token_hash
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Meeting $meeting
 */
class MeetingShare extends BaseModel
{
    use ListsForMeetingOwnerOnly;

    protected $table = 'meeting_shares';

    protected $hidden = ['token_hash'];

    /**
     * The guest's link token, on the row `ShareMeetingAction` has just written and nowhere else:
     * only its hash is stored, so this is the one time it can be told.
     */
    public ?string $issuedToken = null;

    protected function casts(): array
    {
        return [
            'users_id' => 'integer',
            'shared_by_users_id' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meetings_id');
    }

    /**
     * On the ecosystem connection, so an id and not a foreign key.
     */
    public function sharedBy(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'shared_by_users_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $open) => $open
                ->whereNull($this->qualifyColumn('expires_at'))
                ->orWhere($this->qualifyColumn('expires_at'), '>', now())
        );
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isGuest(): bool
    {
        return $this->users_id === null;
    }

    public function issuedToken(): ?string
    {
        return $this->issuedToken;
    }
}
