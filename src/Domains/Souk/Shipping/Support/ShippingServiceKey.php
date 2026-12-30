<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Support;

use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;

final class ShippingServiceKey
{
    public const string TIER_PROVIDER = 'tier';

    public static function forTier(string $code): string
    {
        return self::TIER_PROVIDER . ':' . strtolower(trim($code));
    }

    public static function providerOf(string $service): string
    {
        return strtolower(explode(':', trim($service), 2)[0]);
    }

    public static function providersOf(array $services): array
    {
        return array_values(array_unique(array_map(self::providerOf(...), $services)));
    }

    public static function isValid(mixed $service): bool
    {
        return is_string($service) && ShippingService::isValidCode(trim($service));
    }

    public static function canonical(string $service): string
    {
        $service = trim($service);

        if (! str_contains($service, ':')) {
            return strtolower($service);
        }

        [$provider, $code] = explode(':', $service, 2);

        return strtolower($provider) . ':' . $code;
    }

    public static function normalize(array $services): array
    {
        $normalized = [];

        foreach ($services as $service) {
            $canonical = self::canonical($service);
            $normalized[strtolower($canonical)] ??= $canonical;
        }

        return array_values($normalized);
    }

    public static function matchKey(string $provider, string $serviceCode): string
    {
        return strtolower($provider . ':' . $serviceCode);
    }

    public static function ofQuote(ShippingQuote $quote): string
    {
        return self::matchKey($quote->provider, $quote->serviceCode);
    }
}
