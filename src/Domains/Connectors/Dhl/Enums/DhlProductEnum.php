<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Enums;

enum DhlProductEnum: string
{
    case EXPRESS_DOMESTIC = 'N';
    case EXPRESS_WORLDWIDE = 'P';
    case EXPRESS_12_00 = 'Y';
    case EXPRESS_10_30 = 'M';
    case EXPRESS_EASY = '8';
    case MEDICAL_EXPRESS = 'Q';

    public function label(): string
    {
        return match ($this) {
            self::EXPRESS_DOMESTIC => 'EXPRESS DOMESTIC',
            self::EXPRESS_WORLDWIDE => 'EXPRESS WORLDWIDE',
            self::EXPRESS_12_00 => 'EXPRESS 12:00',
            self::EXPRESS_10_30 => 'EXPRESS 10:30',
            self::EXPRESS_EASY => 'EXPRESS EASY',
            self::MEDICAL_EXPRESS => 'MEDICAL EXPRESS',
        };
    }
}
