<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Notes\Models;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\HumanResources\Meetings\Models\BaseModel;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\NervousSystem\Plan\Models\Plan;

/**
 * @property int $id
 * @property int $meetings_id
 * @property string $text
 * @property string|null $owner
 * @property Carbon|null $due_at
 * @property int|null $at_ms
 * @property bool $is_done
 * @property bool $is_edited_by_user
 * @property int $position
 * @property int|null $plan_id
 * @property int|null $converted_users_id
 * @property Carbon|null $converted_at
 */
class MeetingActionItem extends BaseModel
{
    protected $table = 'meeting_action_items';

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'converted_at' => 'datetime',
            'is_done' => 'boolean',
            'is_edited_by_user' => 'boolean',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meetings_id');
    }

    /**
     * The card on a project board the item was turned into. Plans live on another connection, so it
     * is an id and not a foreign key; a card somebody deleted counts as no card.
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id')->where('is_deleted', 0);
    }

    public static function getByIdFromOwner(
        mixed $id,
        UserInterface $user,
        CompanyInterface $company,
        AppInterface $app
    ): self {
        return self::query()
            ->whereKey($id)
            ->whereHas('meeting', fn (Builder $meeting) => $meeting->fromOwner($user, $company, $app))
            ->first() ?? throw new ModelNotFoundException('No meeting action item found with ID ' . $id);
    }
}
