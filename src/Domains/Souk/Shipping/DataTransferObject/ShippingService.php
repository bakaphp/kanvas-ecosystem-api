<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\DataTransferObject;

use Spatie\LaravelData\Data;

class ShippingService extends Data
{
    public function __construct(
        public readonly string $provider,
        public readonly string $serviceCode,
        public readonly string $serviceName,
    ) {
    }

    public function code(): string
    {
        return "{$this->provider}:{$this->serviceCode}";
    }
}
