<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Models;

use Kanvas\Intelligence\Models\BaseModel;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use LogicException;

class SignalReviewItem extends BaseModel
{
    protected $table = 'orchestrator_signal_review_items';
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => Status::class,
            'resolved_at' => 'datetime',
        ];
    }

    public function transition(Status $next): void
    {
        if ($this->status !== $next && ! $this->status->canTransitionTo($next)) {
            throw new LogicException('Invalid review item transition.');
        }
        $this->status = $next;
        $this->saveOrFail();
    }

    public function reviewStatus(): Status
    {
        return $this->suggested_project_id || $this->record_id ? Status::APPROVAL : Status::TRIAGE;
    }
}
