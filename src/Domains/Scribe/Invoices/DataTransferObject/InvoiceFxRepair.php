<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\DataTransferObject;

use Kanvas\Scribe\Invoices\Models\Invoice;
use Spatie\LaravelData\Data;

/**
 * One invoice booked at a rate of 1 in a ledger of another currency, and what its repair would do. `skipReason`
 * set means it is left for a person.
 */
class InvoiceFxRepair extends Data
{
    public function __construct(
        public readonly Invoice $invoice,
        public readonly ?float $rate,
        public readonly ?string $rateSource,
        public readonly float $totalBaseNow,
        public readonly ?float $totalBaseAfter,
        public readonly ?string $skipReason,
    ) {
    }

    public function repairable(): bool
    {
        return $this->skipReason === null;
    }
}
