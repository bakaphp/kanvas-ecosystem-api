<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Actions;

use Kanvas\Intelligence\ConversationReview\Enums\ReviewStatusEnum;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview;
use Kanvas\Users\Models\Users;

final class ResolveConversationReviewAction
{
    public function __construct(
        private readonly ConversationReview $review,
        private readonly ReviewStatusEnum $status,
        private readonly ?string $note = null,
        private readonly ?Users $user = null,
    ) {
    }

    public function execute(): ConversationReview
    {
        $this->review->fill([
            'status' => $this->status,
            'note' => $this->note,
            'reviewed_by' => $this->user?->getId(),
            'reviewed_at' => now(),
        ])->saveOrFail();

        return $this->review;
    }
}
