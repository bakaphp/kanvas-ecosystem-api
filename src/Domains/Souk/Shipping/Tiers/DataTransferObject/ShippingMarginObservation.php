<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

final readonly class ShippingMarginObservation
{
    public function __construct(
        public float $margin,
        public string $service,
        public float $carrierAmount,
        public string $destination,
        public ?float $previousMargin = null,
        public ?string $previousService = null,
        public ?float $previousCarrierAmount = null,
    ) {
    }
}
