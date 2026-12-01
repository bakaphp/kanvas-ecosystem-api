<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Support\Concerns;

/**
 * The amounts of one priced document line. For a line DTO with `quantity`, `unit_price_native`,
 * `discount_amount_native` and `tax_amount_native`.
 */
trait HasLineAmounts
{
    public function lineSubtotalNative(): float
    {
        return $this->quantity * $this->unit_price_native;
    }

    public function lineTotalNative(): float
    {
        return $this->lineSubtotalNative() - $this->discount_amount_native + $this->tax_amount_native;
    }
}
