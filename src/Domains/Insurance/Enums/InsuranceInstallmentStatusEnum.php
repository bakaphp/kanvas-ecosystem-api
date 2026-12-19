<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Enums;

enum InsuranceInstallmentStatusEnum: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case PAID_UNREPORTED = 'paid_unreported';

    public function isCollected(): bool
    {
        return $this !== self::PENDING;
    }
}
