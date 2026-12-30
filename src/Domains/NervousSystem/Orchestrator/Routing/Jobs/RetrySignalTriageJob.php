<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;

final class RetrySignalTriageJob implements ShouldQueue
{
    use Dispatchable;
    use KanvasJobsTrait;
    use Queueable;

    public function __construct(
        public readonly int $appId,
        public readonly int $companyId,
        public readonly int $reviewId,
        public readonly int $attempt,
    ) {
        $this->onQueue('workflow');
    }

    public function handle(): void
    {
        $this->overwriteAppService(Apps::getById($this->appId));
        $review = SignalReview::query()->fromApp($this->appId)->fromCompany($this->companyId)
            ->notDeleted()->findOrFail($this->reviewId);
        new RequestSignalTriageAction($review->receiver())->recover($this->reviewId, $this->attempt);
    }
}
