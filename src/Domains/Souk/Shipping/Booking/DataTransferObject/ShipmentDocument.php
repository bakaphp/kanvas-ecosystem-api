<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\DataTransferObject;

use Spatie\LaravelData\Data;

class ShipmentDocument extends Data
{
    public function __construct(
        public readonly string $field,
        public readonly string $fileName,
        public readonly string $base64Content,
    ) {
    }
}
