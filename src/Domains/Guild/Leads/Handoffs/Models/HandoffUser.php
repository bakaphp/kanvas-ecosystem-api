<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffResponseEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUserRoleEnum;
use Kanvas\Users\Models\Users;
use Override;

/**
 * A person involved in a handoff: the lead's owner, a manager, a follower. Each answers for
 * themselves whether they saw it.
 */
class HandoffUser extends Model
{
    protected $connection = 'crm';
    protected $table = 'users_handoff';
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'role' => HandoffUserRoleEnum::class,
            'response' => HandoffResponseEnum::class,
            'notified_at' => 'datetime',
            'responded_at' => 'datetime',
            'last_reminded_at' => 'datetime',
        ];
    }

    public function handoff(): BelongsTo
    {
        return $this->belongsTo(Handoff::class, 'handoff_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'users_id');
    }
}
