<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Enums;

enum ModerationVerdictEnum: string
{
    case ALLOWED = 'allowed';
    case BLOCKED = 'blocked';
    case UNAVAILABLE = 'unavailable';

    public function isBlocked(): bool
    {
        return $this === self::BLOCKED;
    }

    public function isAllowed(): bool
    {
        return $this === self::ALLOWED;
    }
}
