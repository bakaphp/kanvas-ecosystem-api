<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Models;

use Baka\Traits\KanvasModelTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Users\Models\Users;
use Override;

/**
 * Append-only history of handoff notifications, one row per notification sent for a lead.
 */
class LeadHandOffNotification extends Model
{
    use KanvasModelTrait;

    public const ?string UPDATED_AT = null;

    protected $connection = 'crm';

    protected $table = 'lead_handoff_notifications';

    protected $fillable = [
        'apps_id',
        'companies_id',
        'leads_id',
        'sequence',
        'handoff_type',
        'reason',
        'summary',
        'assigned_users_id',
        'created_at',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'sequence' => 'int',
            'assigned_users_id' => 'int',
            'created_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'leads_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'assigned_users_id');
    }
}
