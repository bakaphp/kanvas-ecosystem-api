<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Enums;

/**
 * What a person said about a review.
 */
enum ReviewStatusEnum: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case DISMISSED = 'dismissed';
}
