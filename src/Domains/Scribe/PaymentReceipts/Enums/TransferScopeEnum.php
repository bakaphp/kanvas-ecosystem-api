<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PaymentReceipts\Enums;

enum TransferScopeEnum: string
{
    case NATIONAL = 'national';
    case INTERNATIONAL = 'international';

    public function label(): string
    {
        return match ($this) {
            self::NATIONAL => 'Transferencia nacional',
            self::INTERNATIONAL => 'Transferencia internacional',
        };
    }
}
