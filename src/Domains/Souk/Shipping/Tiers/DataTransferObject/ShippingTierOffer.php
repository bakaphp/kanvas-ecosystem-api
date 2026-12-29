<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierPricingModeEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer as ShippingTierOfferModel;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferDestination;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferPrice;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class ShippingTierOffer extends Data
{
    public const float DEFAULT_REFERENCE_WEIGHT = 1.0;

    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly ShippingTier $tier,
        public readonly array $services,
        public readonly ShippingTierPricingModeEnum $pricingMode = ShippingTierPricingModeEnum::CARRIER,
        public readonly ?float $markupPercent = null,
        public readonly ?float $markupAmount = null,
        public readonly ?string $markupCurrency = null,
        public readonly float $referenceWeight = self::DEFAULT_REFERENCE_WEIGHT,
        public readonly bool $isDefault = false,
        public readonly array $destinations = [],
        public readonly array $prices = [],
        public readonly ?float $minMargin = null,
        public readonly ?string $minMarginCurrency = null,
        public readonly ?ShippingDestination $referenceDestination = null,
    ) {
    }

    public static function fromMultiple(
        AppInterface $app,
        Users $user,
        CompanyInterface $company,
        array $data,
    ): self {
        $tier = ShippingTier::getByIdFromCompanyApp((int) $data['shipping_tier_id'], $company, $app);

        return new self(
            app: $app,
            company: $company,
            user: $user,
            tier: $tier,
            services: $data['services'] ?? [],
            pricingMode: ShippingTierPricingModeEnum::from(strtolower((string) ($data['pricing_mode'] ?? 'carrier'))),
            markupPercent: self::floatOrNull($data['markup_percent'] ?? null),
            markupAmount: self::floatOrNull($data['markup_amount'] ?? null),
            markupCurrency: self::currencyFrom($data['markup_currency'] ?? null),
            referenceWeight: (float) ($data['reference_weight'] ?? self::DEFAULT_REFERENCE_WEIGHT),
            isDefault: (bool) ($data['is_default'] ?? false),
            destinations: self::destinationsFrom($data['destinations'] ?? []),
            prices: self::pricesFrom($data['prices'] ?? []),
            minMargin: self::floatOrNull($data['min_margin'] ?? null),
            minMarginCurrency: self::currencyFrom($data['min_margin_currency'] ?? null),
            referenceDestination: self::referenceDestinationFrom($data['reference_destination'] ?? null),
        );
    }

    public static function forUpdate(
        ShippingTierOfferModel $offer,
        AppInterface $app,
        CompanyInterface $company,
        Users $user,
        array $data,
    ): self {
        return new self(
            app: $app,
            company: $company,
            user: $user,
            tier: $offer->tier,
            services: $data['services'] ?? $offer->services,
            pricingMode: ShippingTierPricingModeEnum::from(
                strtolower((string) ($data['pricing_mode'] ?? $offer->pricing_mode))
            ),
            markupPercent: self::floatOrNull(
                array_key_exists('markup_percent', $data) ? $data['markup_percent'] : $offer->markup_percent
            ),
            markupAmount: self::floatOrNull(
                array_key_exists('markup_amount', $data) ? $data['markup_amount'] : $offer->markup_amount
            ),
            markupCurrency: self::currencyFrom(
                array_key_exists('markup_currency', $data) ? $data['markup_currency'] : $offer->markup_currency
            ),
            referenceWeight: (float) ($data['reference_weight'] ?? $offer->reference_weight),
            isDefault: (bool) ($data['is_default'] ?? $offer->is_default),
            destinations: isset($data['destinations'])
                ? self::destinationsFrom($data['destinations'])
                : self::destinationsOf($offer),
            prices: isset($data['prices']) ? self::pricesFrom($data['prices']) : self::pricesOf($offer),
            minMargin: self::floatOrNull(
                array_key_exists('min_margin', $data) ? $data['min_margin'] : $offer->min_margin
            ),
            minMarginCurrency: self::currencyFrom(
                array_key_exists('min_margin_currency', $data)
                    ? $data['min_margin_currency']
                    : $offer->min_margin_currency
            ),
            referenceDestination: self::referenceDestinationFrom(
                array_key_exists('reference_destination', $data)
                    ? $data['reference_destination']
                    : $offer->reference_destination
            ),
        );
    }

    public function toOfferAttributes(): array
    {
        return [
            'services' => ShippingServiceKey::normalize($this->services),
            'pricing_mode' => $this->pricingMode->value,
            'markup_percent' => $this->markupPercent,
            'markup_amount' => $this->markupAmount,
            'markup_currency' => $this->markupCurrency,
            'reference_weight' => $this->referenceWeight,
            'is_default' => $this->isDefault,
            'min_margin' => $this->minMargin,
            'min_margin_currency' => $this->minMarginCurrency,
            'reference_destination' => $this->referenceDestination?->toInput(),
        ];
    }

    private static function referenceDestinationFrom(?array $input): ?ShippingDestination
    {
        if ($input === null) {
            return null;
        }

        return ShippingDestination::forInput([
            ...$input,
            'country' => strtoupper(trim((string) ($input['country'] ?? ''))),
        ]);
    }

    private static function destinationsOf(ShippingTierOfferModel $offer): array
    {
        return $offer->destinations
            ->map(
                fn (ShippingTierOfferDestination $row): ShippingTierDestination => ShippingTierDestination::fromInput([
                    'type' => $row->type,
                    'value' => $row->value,
                ])
            )
            ->all();
    }

    private static function pricesOf(ShippingTierOfferModel $offer): array
    {
        return $offer->prices
            ->map(fn (ShippingTierOfferPrice $price): ShippingTierPrice => ShippingTierPrice::fromInput([
                'currency' => $price->currency,
                'amount' => $price->amount,
            ]))
            ->all();
    }

    private static function destinationsFrom(array $destinations): array
    {
        return array_map(ShippingTierDestination::fromInput(...), $destinations);
    }

    private static function pricesFrom(array $prices): array
    {
        return array_map(ShippingTierPrice::fromInput(...), $prices);
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private static function currencyFrom(mixed $value): ?string
    {
        $currency = Str::trimToNull($value === null ? null : (string) $value);

        return $currency === null ? null : strtoupper($currency);
    }
}
