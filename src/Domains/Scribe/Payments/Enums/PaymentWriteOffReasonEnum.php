<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Enums;

use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;

/**
 * Why the last of an invoice's balance is closed without money: it decides the expense account.
 */
enum PaymentWriteOffReasonEnum: string
{
    case BANK_FEES = 'bank_fees';
    case DISCOUNT = 'discount';
    case SMALL_BALANCE = 'small_balance';

    public function account(): AccountSubTypeEnum
    {
        return match ($this) {
            self::BANK_FEES => AccountSubTypeEnum::BANK_FEES,
            self::DISCOUNT => AccountSubTypeEnum::DISCOUNTS_GIVEN,
            self::SMALL_BALANCE => AccountSubTypeEnum::BAD_DEBT_EXPENSE,
        };
    }
}
