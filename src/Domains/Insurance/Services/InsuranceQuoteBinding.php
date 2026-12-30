<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Services;

use Illuminate\Support\Facades\Cache;
use Kanvas\Insurance\DataTransferObject\QuoteResult;
use Kanvas\Insurance\Enums\InsurancePaymentTermEnum;

class InsuranceQuoteBinding
{
    private const string DEFAULT_TERM = 'default';

    public static function bind(
        int $appId,
        int $userId,
        QuoteResult $quote,
        int $planId,
        ?int $vehicleVariantId = null
    ): void {
        $quoteNumber = $quote->quoteNumber;
        $ttl = (int) config('insurance.quote_binding_ttl', 1800);

        if ($vehicleVariantId === null) {
            Cache::forget(self::vehicleKey($appId, $userId, $quoteNumber));
        } else {
            Cache::put(
                self::vehicleKey($appId, $userId, $quoteNumber),
                $vehicleVariantId,
                $ttl
            );
        }

        Cache::put(
            self::key($appId, $userId, $quoteNumber),
            $planId,
            $ttl
        );
        Cache::put(
            self::pricesKey($appId, $userId, $quoteNumber),
            self::pricesOf($quote),
            $ttl
        );
        Cache::put(
            self::seenKey($appId, $userId, $quoteNumber),
            $planId,
            (int) config('insurance.quote_binding_seen_ttl', 86400)
        );
    }

    public static function wasBound(int $appId, int $userId, string $quoteNumber): bool
    {
        return Cache::has(self::seenKey($appId, $userId, $quoteNumber));
    }

    public static function planIdFor(int $appId, int $userId, string $quoteNumber): ?int
    {
        $planId = Cache::get(self::key($appId, $userId, $quoteNumber));

        return $planId === null ? null : (int) $planId;
    }

    public static function vehicleVariantIdFor(int $appId, int $userId, string $quoteNumber): ?int
    {
        $variantId = Cache::get(self::vehicleKey($appId, $userId, $quoteNumber));

        return $variantId === null ? null : (int) $variantId;
    }

    public static function priceFor(
        int $appId,
        int $userId,
        string $quoteNumber,
        ?InsurancePaymentTermEnum $term
    ): ?float {
        $prices = Cache::get(self::pricesKey($appId, $userId, $quoteNumber), []);
        $price = (float) ($prices[$term?->value ?? self::DEFAULT_TERM] ?? 0);

        return $price > 0 ? $price : null;
    }

    private static function pricesOf(QuoteResult $quote): array
    {
        $prices = [
            self::DEFAULT_TERM => $quote->total,
            InsurancePaymentTermEnum::ANNUAL->value => $quote->total,
        ];

        foreach ($quote->paymentOptions as $option) {
            $prices[$option->term->value] = $option->amount;
        }

        return $prices;
    }

    private static function pricesKey(int $appId, int $userId, string $quoteNumber): string
    {
        return sprintf('insuranceQuoteBindingPrices-%d-%d-%s', $appId, $userId, md5($quoteNumber));
    }

    private static function vehicleKey(int $appId, int $userId, string $quoteNumber): string
    {
        return sprintf('insuranceQuoteBindingVehicle-%d-%d-%s', $appId, $userId, md5($quoteNumber));
    }

    private static function seenKey(int $appId, int $userId, string $quoteNumber): string
    {
        return sprintf('insuranceQuoteBindingSeen-%d-%d-%s', $appId, $userId, md5($quoteNumber));
    }

    private static function key(int $appId, int $userId, string $quoteNumber): string
    {
        return sprintf('insuranceQuoteBinding-%d-%d-%s', $appId, $userId, md5($quoteNumber));
    }
}
