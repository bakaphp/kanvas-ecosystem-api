<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\DataTransferObject;

use Baka\Support\Money;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionOperatorEnum;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionTypeEnum;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingMixedCartEnum;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Spatie\LaravelData\Data;

class FreeShippingRuleEvaluator extends Data
{
    public const string CHEAPEST_SERVICE = 'cheapest';

    public function __construct(
        public readonly ?int $id = null,
        public readonly ?string $name = null,
        public readonly array $minSubtotal = [],
        public readonly array $maxSubtotal = [],
        public readonly array $minItemPrice = [],
        public readonly array $countries = [],
        public readonly array $regions = [],
        public readonly array $products = [],
        public readonly array $categories = [],
        public readonly array $collections = [],
        public readonly array $services = [self::CHEAPEST_SERVICE],
        public readonly FreeShippingMixedCartEnum $mixedCart = FreeShippingMixedCartEnum::ALL_OR_NOTHING,
    ) {
    }

    public static function forCoupon(): self
    {
        return new self();
    }

    public static function fromSnapshot(array $snapshot): self
    {
        $values = fn (FreeShippingConditionTypeEnum $type): array => array_values(array_unique(array_map(
            fn (array $condition): string => (string) $condition['value'],
            self::conditionsOf($snapshot, $type)
        )));
        $ids = fn (FreeShippingConditionTypeEnum $type): array => array_map('intval', $values($type));

        return new self(
            id: $snapshot['id'],
            name: $snapshot['name'],
            minSubtotal: self::amountsOf($snapshot, FreeShippingConditionTypeEnum::MIN_SUBTOTAL),
            maxSubtotal: self::amountsOf($snapshot, FreeShippingConditionTypeEnum::MAX_SUBTOTAL),
            minItemPrice: self::amountsOf($snapshot, FreeShippingConditionTypeEnum::MIN_ITEM_PRICE),
            countries: array_map('strtoupper', $values(FreeShippingConditionTypeEnum::COUNTRY)),
            regions: $ids(FreeShippingConditionTypeEnum::REGION),
            products: $ids(FreeShippingConditionTypeEnum::PRODUCT),
            categories: $ids(FreeShippingConditionTypeEnum::CATEGORY),
            collections: $ids(FreeShippingConditionTypeEnum::COLLECTION),
            services: array_map('strtolower', $snapshot['services']),
            mixedCart: FreeShippingMixedCartEnum::from($snapshot['mixed_cart']),
        );
    }

    public function withoutMinimum(): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            maxSubtotal: $this->maxSubtotal,
            minItemPrice: $this->minItemPrice,
            countries: $this->countries,
            regions: $this->regions,
            products: $this->products,
            categories: $this->categories,
            collections: $this->collections,
            services: $this->services,
            mixedCart: $this->mixedCart,
        );
    }

    public function customerAmountFor(float $carrierAmount, float $share): float
    {
        return Money::cents(Money::of($carrierAmount)->multipliedBy(Money::of($share)));
    }

    public function hasMinimum(): bool
    {
        return $this->minSubtotal !== [];
    }

    public function hasMaximum(): bool
    {
        return $this->maxSubtotal !== [];
    }

    public function minSubtotalFor(string $currency): ?float
    {
        return self::amountFor($this->minSubtotal, $currency);
    }

    public function maxSubtotalFor(string $currency): ?float
    {
        return self::amountFor($this->maxSubtotal, $currency);
    }

    public function acceptsUnitPrice(float $unitPrice, string $currency): bool
    {
        if ($this->minItemPrice === []) {
            return true;
        }

        $minimum = self::amountFor($this->minItemPrice, $currency);

        return $minimum !== null && Money::of($unitPrice)->isGreaterThanOrEqualTo(Money::of($minimum));
    }

    public function coversCountry(string $countryCode): bool
    {
        return $this->countries === [] || in_array(strtoupper(trim($countryCode)), $this->countries, true);
    }

    public function coversRegion(Regions $region): bool
    {
        return $this->regions === [] || in_array((int) $region->getId(), $this->regions, true);
    }

    public function coversDestination(ShippingDestination $destination, Regions $region): bool
    {
        return $this->coversCountry($destination->countryCode)
            && $this->coversRegion($region);
    }

    public function usesCategories(): bool
    {
        return $this->categories !== [];
    }

    public function usesCollections(): bool
    {
        return $this->collections !== [];
    }

    public function inScope(Variants $variant, array $categoryIds, array $tagIds): bool
    {
        return ($this->products === [] || in_array((int) $variant->products_id, $this->products, true))
            && ($this->categories === [] || array_intersect($this->categories, $categoryIds) !== [])
            && ($this->collections === [] || array_intersect($this->collections, $tagIds) !== []);
    }

    public function wantsCheapestOnly(): bool
    {
        return in_array(self::CHEAPEST_SERVICE, $this->services, true);
    }

    public function coversService(string $provider, string $serviceCode, ?string $tier = null): bool
    {
        return in_array(ShippingServiceKey::matchKey($provider, $serviceCode), $this->services, true)
            || ($tier !== null && in_array(ShippingServiceKey::forTier($tier), $this->services, true));
    }

    private static function amountsOf(array $snapshot, FreeShippingConditionTypeEnum $type): array
    {
        $amounts = [];

        foreach (self::conditionsOf($snapshot, $type) as $condition) {
            $amounts[strtoupper((string) $condition['currency'])] = (float) $condition['amount'];
        }

        return $amounts;
    }

    private static function amountFor(array $amounts, string $currency): ?float
    {
        $amount = $amounts[strtoupper(trim($currency))] ?? null;

        return $amount === null ? null : (float) $amount;
    }

    private static function conditionsOf(array $snapshot, FreeShippingConditionTypeEnum $type): array
    {
        return array_filter(
            $snapshot['conditions'],
            fn (array $condition): bool => $condition['type'] === $type->value
                && $condition['operator'] === FreeShippingConditionOperatorEnum::IN->value
        );
    }
}
