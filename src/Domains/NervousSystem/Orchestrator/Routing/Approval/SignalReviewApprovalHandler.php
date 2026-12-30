<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Approval;

use Kanvas\Approvals\Contracts\NonDiscardableApproval;
use Kanvas\Intelligence\Agents\Contracts\AgentApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\Social\Messages\Models\Message;
use Override;

final class SignalReviewApprovalHandler implements AgentApprovalHandler, NonDiscardableApproval
{
    public const string KIND = 'signal_review';

    #[Override]
    public static function requiresItemResolution(): bool
    {
        return true;
    }

    #[Override]
    public function approve(Message $message, array $context): void
    {
        SignalReview::query()->fromApp($message->apps_id)->fromCompany($message->companies_id)->notDeleted()
            ->where('approval_message_id', $message->getId())->where('status', 'resolved')->firstOrFail();
    }
}
