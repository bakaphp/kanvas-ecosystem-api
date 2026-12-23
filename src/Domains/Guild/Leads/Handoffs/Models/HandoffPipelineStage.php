<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Override;

class HandoffPipelineStage extends Model
{
    protected $connection = 'crm';
    protected $table = 'handoff_pipeline_stages';
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'kind' => HandoffStageKindEnum::class,
        ];
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(HandoffPipeline::class, 'handoff_pipeline_id');
    }
}
