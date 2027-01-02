<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Guild\Campaigns\Enums\CampaignEventStateEnum;
use Override;

class CampaignEvent extends Model
{
    protected $connection = 'crm';
    protected $table = 'lead_campaign_events';
    protected $guarded = ['id'];

    #[Override]
    protected function casts(): array
    {
        return [
            'state' => CampaignEventStateEnum::class,
            'payload' => Json::class,
            'occurred_at' => 'datetime',
            'applied_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('state', CampaignEventStateEnum::PENDING->value);
    }
}
