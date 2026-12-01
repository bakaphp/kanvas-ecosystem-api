<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\DataTransferObject;

use Kanvas\Scribe\Invoices\Enums\AllocationSourceTypeEnum;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentWithholdingTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentWriteOffReasonEnum;

/**
 * A part of an invoice a payment settles without money arriving: a write-off or a tax the customer withheld.
 */
final readonly class PaymentAdjustment
{
    private function __construct(
        public AllocationSourceTypeEnum $sourceType,
        public AccountSubTypeEnum $account,
        public string $kind,
        public float $amountNative,
    ) {
    }

    public static function writeOff(PaymentWriteOffReasonEnum $reason, float $amountNative): self
    {
        return new self(
            AllocationSourceTypeEnum::WRITE_OFF,
            $reason->account(),
            $reason->value,
            $amountNative
        );
    }

    public static function withholding(PaymentWithholdingTypeEnum $type, float $amountNative): self
    {
        return new self(
            AllocationSourceTypeEnum::WITHHOLDING,
            $type->account(),
            $type->value,
            $amountNative
        );
    }
}
