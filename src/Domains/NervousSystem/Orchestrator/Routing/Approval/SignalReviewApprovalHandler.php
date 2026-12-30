<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Approval;

use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\Social\Messages\Models\Message;
use Override;

final class SignalReviewApprovalHandler extends ProjectRoutingApprovalHandler
{
    public const string KIND = 'signal_review';

    #[Override]
    public function assertDecisionAllowed(ApprovalRequest $request, bool $approve): void
    {
        parent::assertDecisionAllowed($request, $approve);
        $this->completedReview($request->resolveEntity());
    }

    #[Override]
    public function approve(Message $message, array $context): void
    {
        $review = $this->completedReview($message);
        $review->state = 'resolved';
        $review->saveOrFail();
    }

    private function completedReview(Message $message): SignalReview
    {
        $review = SignalReview::forMessage($message);
        if ($review->items()->where('status', '!=', Status::RESOLVED)->exists()) {
            throw new ValidationException('Resolve each signal item before approving.');
        }

        return $review;
    }
}
