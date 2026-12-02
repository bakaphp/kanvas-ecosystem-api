<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Enums;

/**
 * What kind of credit drove this allocation. Drives the JE composer's posting decision.
 */
enum AllocationSourceTypeEnum: string
{
    case PAYMENT = 'payment';
    case CREDIT_NOTE = 'credit_note';
    case PREPAYMENT = 'prepayment';
    case OVERPAYMENT = 'overpayment';
    case WALLET = 'wallet';
    case MANUAL = 'manual';
    case WRITE_OFF = 'write_off';
    case WITHHOLDING = 'withholding';

    /**
     * Settles part of an invoice without drawing on the payment's money, so it never counts against what the
     * payment is worth.
     */
    public function isNonCash(): bool
    {
        return in_array($this->value, self::nonCashValues(), true);
    }

    /**
     * @return list<string>
     */
    public static function nonCashValues(): array
    {
        return [self::WRITE_OFF->value, self::WITHHOLDING->value];
    }
}
