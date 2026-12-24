<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Models;

use Baka\Traits\NoAppRelationshipTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Intelligence\Models\BaseModel;
use Override;

/**
 * Class FollowUpDay
 *
 * @deprecated v1 follow-up engine (stage.config.follow_up + agent-driven loop)
 *             replaced this. Slated for deletion after the deprecation window —
 *             see docs/intelligence/follow-up-deprecation-spec.md kill list.
 *
 * @property int $id
 * @property int $follow_ups_id
 * @property int $pipeline_stages_id
 * @property string $name
 * @property int $time_value
 * @property string $time_unit
 * @property bool $calendar_day
 * @property int $move_to_stage_id
 */

class FollowUpDay extends BaseModel
{
    use CascadeSoftDeletes;
    use NoAppRelationshipTrait;

    protected $table = 'follow_up_days';
    protected $guarded = [];

    protected $cascadeDeletes = ['templates'];

    #[Override]
    public function scopeFromApp(Builder $query, mixed $app = null): Builder
    {
        return $query->whereHas('followUp', fn (Builder $parent) => $parent->fromApp($app));
    }

    #[Override]
    public function scopeFromCompany(Builder $query, mixed $company = null): Builder
    {
        return $query->whereHas('followUp', fn (Builder $parent) => $parent->fromCompany($company));
    }

    public function followUp(): BelongsTo
    {
        return $this->belongsTo(FollowUp::class, 'follow_ups_id');
    }

    public function pipelineStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stages_id');
    }

    public function templates(): HasMany
    {
        return $this->hasMany(FollowUpTemplate::class, 'follow_up_days_id');
    }
}
