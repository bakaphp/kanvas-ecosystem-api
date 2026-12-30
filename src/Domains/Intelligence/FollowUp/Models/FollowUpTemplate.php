<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Models;

use Baka\Traits\NoAppRelationshipTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Intelligence\Models\BaseModel;
use Override;

/**
 * Class FollowUpTemplate
 *
 * @deprecated v1 follow-up engine (Templates row referenced from
 *             stage.config.follow_up.channels[].template.name) replaced this.
 *             Slated for deletion — see docs/intelligence/follow-up-deprecation-spec.md.
 *
 * @property int $id
 * @property int $follow_up_days_id
 * @property string $communication_channel
 * @property string $name
 * @property string $template
 */

class FollowUpTemplate extends BaseModel
{
    use NoAppRelationshipTrait;
    protected $table = 'follow_up_templates';
    protected $guarded = [];

    #[Override]
    public function scopeFromApp(Builder $query, mixed $app = null): Builder
    {
        return $query->whereHas('followUpDay', fn (Builder $parent) => $parent->fromApp($app));
    }

    #[Override]
    public function scopeFromCompany(Builder $query, mixed $company = null): Builder
    {
        return $query->whereHas('followUpDay', fn (Builder $parent) => $parent->fromCompany($company));
    }

    public function followUpDay(): BelongsTo
    {
        return $this->belongsTo(FollowUpDay::class, 'follow_up_days_id');
    }
}
