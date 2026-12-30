<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Enums;

enum ConversationVerdictEnum: string
{
    case GOOD = 'good';
    case CHECK = 'check';
    case BAD = 'bad';

    public function weight(): int
    {
        return match ($this) {
            self::GOOD => 0,
            self::CHECK => 1,
            self::BAD => 2,
        };
    }
}
