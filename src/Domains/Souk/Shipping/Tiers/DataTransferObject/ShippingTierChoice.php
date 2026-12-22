<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;

final readonly class ShippingTierChoice
{
    public function __construct(
        public ShippingQuote $quote,
        public float $customerAmount,
    ) {
    }
}
