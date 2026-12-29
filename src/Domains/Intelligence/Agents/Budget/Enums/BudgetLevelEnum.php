<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\Enums;

enum BudgetLevelEnum: int
{
    case WARNING = 80;
    case REACHED = 100;

    public static function forPercent(?float $percent): ?self
    {
        return match (true) {
            $percent === null => null,
            $percent >= (float) self::REACHED->value => self::REACHED,
            $percent >= (float) self::WARNING->value => self::WARNING,
            default => null,
        };
    }
}
