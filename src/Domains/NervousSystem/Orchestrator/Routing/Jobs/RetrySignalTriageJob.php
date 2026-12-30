<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;

class RetrySignalTriageJob implements ShouldQueue
{
    use KanvasJobsTrait;
    use Queueable;

    public function __construct(
        public readonly int $appId,
        public readonly int $companyId,
        public readonly int $reviewId,
        public readonly int $attempt,
    ) {
        $this->onQueue('nervous-system-project');
    }

    public function handle(): void
    {
        $this->overwriteAppService(Apps::getById($this->appId));
        $review = SignalReview::query()->fromApp($this->appId)->fromCompany($this->companyId)
            ->notDeleted()->findOrFail($this->reviewId);
        new RequestSignalTriageAction($review->receiver())->resume($review, $this->attempt);
    }
}
