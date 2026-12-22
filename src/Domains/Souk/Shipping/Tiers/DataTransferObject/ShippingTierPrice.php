<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

final readonly class ShippingTierPrice
{
    public function __construct(
        public string $currency,
        public float $amount,
    ) {
    }

    public static function fromInput(array $input): self
    {
        return new self(
            currency: strtoupper(trim((string) $input['currency'])),
            amount: (float) $input['amount'],
        );
    }
}
