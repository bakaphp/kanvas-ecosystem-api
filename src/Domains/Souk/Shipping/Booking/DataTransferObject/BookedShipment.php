<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\DataTransferObject;

use Spatie\LaravelData\Data;

class BookedShipment extends Data
{
    public function __construct(
        public readonly string $trackingNumber,
        public readonly ?string $trackingUrl = null,
        public readonly ?float $carrierCharge = null,
        public readonly array $documents = [],
        public readonly array $response = [],
    ) {
    }
}
