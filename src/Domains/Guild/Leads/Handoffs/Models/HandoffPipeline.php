<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Models;

use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;

/**
 * The stages a handoff goes through. One global pipeline today (`apps_id = 0`, `companies_id = 0`),
 * seeded by the migration: every company's handoffs use it.
 */
class HandoffPipeline extends Model
{
    use UuidTrait;

    protected $connection = 'crm';
    protected $table = 'handoff_pipelines';
    protected $guarded = [];

    public static function default(): self
    {
        return self::query()
            ->where('apps_id', 0)
            ->where('companies_id', 0)
            ->where('is_default', 1)
            ->where('is_deleted', 0)
            ->first() ?? throw new ModelNotFoundException('There is no default handoff pipeline.');
    }

    public function stages(): HasMany
    {
        return $this->hasMany(HandoffPipelineStage::class, 'handoff_pipeline_id')
            ->where('is_deleted', 0)
            ->orderBy('weight');
    }

    public function stageOf(HandoffStageKindEnum $kind): HandoffPipelineStage
    {
        return $this->stages->firstWhere('kind', $kind)
            ?? throw new ModelNotFoundException('The handoff pipeline has no ' . $kind->value . ' stage.');
    }
}
