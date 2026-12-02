<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Enums;

use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;

/**
 * A tax a customer kept back when paying and owes the authority on our behalf (in the DR: ITBIS and ISR
 * retentions). It is an asset: a credit against the tax we declare, backed by the customer's certificate.
 */
enum PaymentWithholdingTypeEnum: string
{
    case SALES_TAX = 'sales_tax';
    case INCOME_TAX = 'income_tax';

    public function account(): AccountSubTypeEnum
    {
        return match ($this) {
            self::SALES_TAX => AccountSubTypeEnum::SALES_TAX_WITHHELD_BY_CUSTOMERS,
            self::INCOME_TAX => AccountSubTypeEnum::INCOME_TAX_WITHHELD_BY_CUSTOMERS,
        };
    }
}
