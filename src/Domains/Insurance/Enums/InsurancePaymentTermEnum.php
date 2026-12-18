<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Enums;

enum InsurancePaymentTermEnum: string
{
    case ANNUAL = 'annual';
    case SEMIANNUAL = 'semiannual';
    case QUARTERLY = 'quarterly';
    case MONTHLY = 'monthly';
    case FOUR_MONTHLY = 'four_monthly';

    public function installments(): int
    {
        return match ($this) {
            self::ANNUAL => 1,
            self::SEMIANNUAL => 2,
            self::QUARTERLY, self::FOUR_MONTHLY => 4,
            self::MONTHLY => 12,
        };
    }

    public function monthsBetweenInstallments(): ?int
    {
        return match ($this) {
            self::MONTHLY => 1,
            self::FOUR_MONTHLY => 4,
            default => null,
        };
    }
}
