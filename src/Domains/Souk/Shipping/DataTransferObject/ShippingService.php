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

    public static function isValidCode(string $code): bool
    {
        return preg_match('/^[^:\s\x00]+:[^:\s\x00]+\z/', $code) === 1;
    }
}
