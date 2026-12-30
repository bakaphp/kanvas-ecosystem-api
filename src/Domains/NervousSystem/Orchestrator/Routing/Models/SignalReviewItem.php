<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Models;

use Kanvas\NervousSystem\Models\BaseModel;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;

class SignalReviewItem extends BaseModel
{
    protected $table = 'orchestrator_signal_review_items';
    protected $guarded = ['id'];
    protected $hidden = ['held'];

    protected function casts(): array
    {
        return ['held' => 'encrypted:array', 'status' => SignalReviewItemStatusEnum::class];
    }

    public function signal(InboundSignal $parent): InboundSignal
    {
        if (! $this->segment_index) {
            return $parent;
        }
        $held = $this->held;

        return $parent->segment($held['title'], $held['content'], (int) $this->segment_index);
    }

    public function suggestedProjectId(): ?int
    {
        return $this->suggested_type === 'project' ? $this->suggested_id : null;
    }

    public function requestedStatus(): SignalReviewItemStatusEnum
    {
        return $this->suggested_id ? SignalReviewItemStatusEnum::APPROVAL : SignalReviewItemStatusEnum::TRIAGE;
    }

    public function projection(): array
    {
        return [
            'id' => $this->getId(),
            'external_id' => $this->external_id,
            'ingest_type' => $this->ingest_type,
            'title' => $this->held['title'],
            'status' => $this->status === SignalReviewItemStatusEnum::PENDING
                ? $this->requestedStatus()->value : $this->status->value,
            'reason' => $this->reason,
            'suggested_project_id' => $this->suggestedProjectId(),
            'suggested_type' => $this->suggested_type,
            'suggested_id' => $this->suggested_id,
            'destination_type' => $this->destination_type,
            'destination_id' => $this->destination_id,
        ];
    }
}
