<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Approval;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Approvals\Contracts\ApprovalDecisionGuard;
use Kanvas\Approvals\Contracts\ApprovalRejectionHandlerInterface;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalReviewItemStatusEnum as Status;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\Social\Messages\Contracts\WakesAuthorOnReply;
use Kanvas\Social\Messages\Models\Message;
use Override;

final class SignalReviewApprovalHandler extends ProjectRoutingApprovalHandler implements ApprovalDecisionGuard, ApprovalRejectionHandlerInterface, WakesAuthorOnReply
{
    public const string KIND = 'signal_review';

    #[Override]
    public function assertDecisionAllowed(ApprovalRequest $request, bool $approve): void
    {
        if ($approve) {
            $this->completedReview($request->resolveEntity());
        }
    }

    #[Override]
    public function reject(ApprovalRequest $request, ?UserInterface $approver, ?string $reason): array
    {
        $review = SignalReview::forMessage($request->resolveEntity());
        if (! $approver || (int) $review->approval_request_id !== $request->getId()) {
            throw new ValidationException('Invalid review rejection.');
        }
        $review->claimed(fn () => $review->getConnection()->transaction(function () use ($review, $approver, $reason): void {
            foreach ($review->items()->whereNotIn('status', Status::TERMINAL)->lockForUpdate()->get() as $item) {
                ResolveSignalReviewItemAction::dismiss(
                    $item,
                    $approver->getId(),
                    trim((string) $reason) ?: 'Routing approval rejected.',
                    $review,
                );
            }
            $review->state = 'resolved';
            $review->saveOrFail();
        }));

        return ['review_id' => $review->getId()];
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
        if ($review->items()->whereNotIn('status', Status::TERMINAL)->exists()) {
            throw new ValidationException('Resolve each signal item before approving.');
        }

        return $review;
    }
}
