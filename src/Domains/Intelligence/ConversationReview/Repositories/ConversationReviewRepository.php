<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Repositories;

use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview;

final class ConversationReviewRepository
{
    /**
     * The newest review that already covers this one: nobody wrote after it, and it starts as early.
     */
    public static function latestFor(LeadConversation $conversation): ?ConversationReview
    {
        return ConversationReview::query()
            ->fromApp($conversation->lead->app)
            ->notDeleted()
            ->where('leads_id', $conversation->lead->getId())
            ->where('last_message_id', $conversation->lastMessageId())
            ->where('period_from', '<=', $conversation->firstDay())
            ->latest('id')
            ->first();
    }
}
