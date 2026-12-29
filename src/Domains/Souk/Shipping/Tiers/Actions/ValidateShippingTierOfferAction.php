<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Support\Money;
use Illuminate\Support\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Regions\Services\RegionResolutionService;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierDestination;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPrice;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierDestinationTypeEnum;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierPricingModeEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferDestination;

class ValidateShippingTierOfferAction
{
    public const float MAX_AMOUNT = 999999999999.0;

    public const int AMOUNT_SCALE = 3;

    public const float MAX_MARKUP_PERCENT = 1000.0;

    public const float MAX_REFERENCE_WEIGHT = 99999.999;

    private ?Collection $loadedRegions = null;

    public function __construct(protected ShippingTierOfferData $data, protected ?ShippingTierOffer $existing = null)
    {
    }

    public function execute(): void
    {
        self::assertValidServices($this->data->services);
        self::assertValidReferenceWeight($this->data->referenceWeight);
        $this->assertPricing();
        $this->assertDestinationShape();

        $others = $this->otherOffers();

        $this->assertDefaultIsUnique($others);
        $this->assertDestinationsAreFree($others);
        $this->assertRegionsMatchPricing();
        $this->assertMinimumMargin();
    }

    public static function assertValidServices(array $services): void
    {
        if ($services === [] || ! array_is_list($services)) {
            throw new ValidationException('services needs at least one "provider:service" entry');
        }

        foreach ($services as $service) {
            if (! ShippingServiceKey::isValid($service)) {
                throw new ValidationException(
                    'Invalid service "' . (is_string($service) ? $service : '') . '": use "provider:service"'
                );
            }

            if (ShippingServiceKey::providerOf($service) === ShippingServiceKey::TIER_PROVIDER) {
                throw new ValidationException(
                    'Invalid service "' . $service . '": an offer needs a carrier service, not another tier'
                );
            }
        }
    }

    public static function assertValidReferenceWeight(float $weight): void
    {
        if ($weight <= 0 || $weight > self::MAX_REFERENCE_WEIGHT || self::hasTooManyDecimals($weight)) {
            throw new ValidationException(
                'reference_weight must be greater than zero, up to ' . self::MAX_REFERENCE_WEIGHT
                . ' with at most ' . self::AMOUNT_SCALE . ' decimals'
            );
        }
    }

    private function assertPricing(): void
    {
        match ($this->data->pricingMode) {
            ShippingTierPricingModeEnum::CARRIER => $this->assertCarrierPricing(),
            ShippingTierPricingModeEnum::CARRIER_PLUS => $this->assertCarrierPlusPricing(),
            ShippingTierPricingModeEnum::FIXED => $this->assertFixedPricing(),
        };
    }

    private function assertMinimumMargin(): void
    {
        $this->assertReferenceDestination();

        $minimum = $this->data->minMargin;
        $currency = $this->data->minMarginCurrency;

        if ($minimum === null) {
            if ($currency !== null) {
                throw new ValidationException('min_margin_currency only applies with min_margin');
            }

            return;
        }

        $this->assertAmount($minimum, 'min_margin');

        if ($currency === null || ! Money::isCurrencyCode($currency)) {
            throw new ValidationException('min_margin needs a valid min_margin_currency code');
        }

        if (($this->data->markupAmount !== null && $this->data->markupCurrency !== $currency)
            || ($this->data->prices !== [] && ! in_array($currency, $this->priceCurrencies(), true))) {
            throw new ValidationException('min_margin_currency must be a currency the offer prices in');
        }

        if ($this->regions()->isNotEmpty() && ! $this->regions()->contains(
            fn (Regions $region): bool => strtoupper((string) $region->currency?->code) === $currency
        )) {
            throw new ValidationException('None of the offer regions sells in ' . $currency);
        }

        if ($this->data->referenceDestination === null && $this->countries() === []) {
            throw new ValidationException('min_margin needs a reference_destination for an offer without countries');
        }
    }

    private function assertReferenceDestination(): void
    {
        $country = $this->data->referenceDestination?->countryCode;

        if ($country === null) {
            return;
        }

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new ValidationException('reference_destination needs a two-letter ISO country code');
        }

        if ($this->countries() !== [] && ! in_array($country, $this->countries(), true)) {
            throw new ValidationException('reference_destination must be one of the offer countries');
        }
    }

    private function countries(): array
    {
        $countries = [];

        foreach ($this->data->destinations as $destination) {
            if ($destination->type === ShippingTierDestinationTypeEnum::COUNTRY) {
                $countries[] = $destination->value;
            }
        }

        return $countries;
    }

    private function priceCurrencies(): array
    {
        return array_map(fn (ShippingTierPrice $price): string => $price->currency, $this->data->prices);
    }

    private function assertCarrierPricing(): void
    {
        $this->assertNoMarkup('carrier');
        $this->assertNoPrices('carrier');
    }

    private function assertCarrierPlusPricing(): void
    {
        $this->assertNoPrices('carrier_plus');

        if ($this->data->markupPercent === null && $this->data->markupAmount === null) {
            throw new ValidationException('carrier_plus needs markup_percent, markup_amount or both');
        }

        if ($this->data->markupPercent !== null
            && ($this->data->markupPercent < 0
                || $this->data->markupPercent > self::MAX_MARKUP_PERCENT
                || self::hasTooManyDecimals($this->data->markupPercent))) {
            throw new ValidationException(
                'markup_percent must be between 0 and ' . self::MAX_MARKUP_PERCENT
                . ' with at most ' . self::AMOUNT_SCALE . ' decimals'
            );
        }

        if ($this->data->markupAmount === null) {
            if ($this->data->markupCurrency !== null) {
                throw new ValidationException('markup_currency only applies with markup_amount');
            }

            return;
        }

        $this->assertAmount($this->data->markupAmount, 'markup_amount');

        if ($this->data->markupCurrency === null || ! Money::isCurrencyCode($this->data->markupCurrency)) {
            throw new ValidationException('markup_amount needs a valid markup_currency code');
        }
    }

    private function assertFixedPricing(): void
    {
        $this->assertNoMarkup('fixed');

        if ($this->data->prices === []) {
            throw new ValidationException('fixed pricing needs at least one price');
        }

        $seen = [];

        foreach ($this->data->prices as $price) {
            if (! Money::isCurrencyCode($price->currency)) {
                throw new ValidationException('A price needs a valid currency code');
            }

            if (isset($seen[$price->currency])) {
                throw new ValidationException('Duplicated price for ' . $price->currency);
            }

            $this->assertAmount($price->amount, 'A price amount');
            $seen[$price->currency] = true;
        }
    }

    private function assertNoMarkup(string $mode): void
    {
        if ($this->data->markupPercent !== null
            || $this->data->markupAmount !== null
            || $this->data->markupCurrency !== null) {
            throw new ValidationException('Markups do not apply to ' . $mode . ' pricing');
        }
    }

    private function assertNoPrices(string $mode): void
    {
        if ($this->data->prices !== []) {
            throw new ValidationException('Fixed prices do not apply to ' . $mode . ' pricing');
        }
    }

    private function assertAmount(float $amount, string $label): void
    {
        if ($amount < 0 || $amount > self::MAX_AMOUNT || self::hasTooManyDecimals($amount)) {
            throw new ValidationException(
                $label . ' must be zero or more, up to ' . self::MAX_AMOUNT
                . ' with at most ' . self::AMOUNT_SCALE . ' decimals'
            );
        }
    }

    private static function hasTooManyDecimals(float $value): bool
    {
        return round($value, self::AMOUNT_SCALE) !== $value;
    }

    private function assertDestinationShape(): void
    {
        if ($this->data->isDefault && $this->data->destinations !== []) {
            throw new ValidationException('The default offer of a tier cannot have destinations');
        }

        if (! $this->data->isDefault && $this->data->destinations === []) {
            throw new ValidationException('An offer needs at least one destination unless it is the default');
        }

        $seen = [];

        foreach ($this->data->destinations as $destination) {
            $this->assertDestination($destination);

            $key = $destination->key();
            if (isset($seen[$key])) {
                throw new ValidationException('Duplicated destination ' . $key);
            }

            $seen[$key] = true;
        }

        $this->assertRegionsExist();
    }

    private function assertDestination(ShippingTierDestination $destination): void
    {
        if ($destination->type === ShippingTierDestinationTypeEnum::COUNTRY
            && preg_match('/^[A-Z]{2}$/', $destination->value) !== 1) {
            throw new ValidationException('A country destination needs a two-letter ISO country code');
        }

        if ($destination->type === ShippingTierDestinationTypeEnum::REGION
            && (string) (int) $destination->value !== $destination->value) {
            throw new ValidationException('A region destination needs a numeric region id');
        }
    }

    private function assertRegionsExist(): void
    {
        $ids = $this->regionIds();
        $missing = array_values(array_diff($ids, $this->regions()->keys()->map(fn ($id): int => (int) $id)->all()));

        if ($missing !== []) {
            throw new ValidationException('Unknown region ids for this company: ' . implode(', ', $missing));
        }
    }

    private function regionIds(): array
    {
        $ids = [];

        foreach ($this->data->destinations as $destination) {
            if ($destination->type === ShippingTierDestinationTypeEnum::REGION) {
                $ids[] = (int) $destination->value;
            }
        }

        return array_values(array_unique($ids));
    }

    private function regions(): Collection
    {
        return $this->loadedRegions ??= $this->loadRegions();
    }

    private function loadRegions(): Collection
    {
        $ids = $this->regionIds();

        if ($ids === []) {
            return collect();
        }

        return new RegionResolutionService($this->data->app)
            ->visibleTo($this->data->company)
            ->with('currency')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    private function otherOffers(): Collection
    {
        return ShippingTierOffer::query()
            ->fromApp($this->data->app->getId())
            ->fromCompany($this->data->company->getId())
            ->notDeleted()
            ->where('shipping_tiers_id', $this->data->tier->getId())
            ->when($this->existing !== null, fn ($query) => $query->whereKeyNot($this->existing->getId()))
            ->with('destinations')
            ->get();
    }

    private function assertDefaultIsUnique(Collection $others): void
    {
        if ($this->data->isDefault && $others->contains(fn (ShippingTierOffer $offer): bool => $offer->is_default)) {
            throw new ValidationException('This tier already has a default offer');
        }
    }

    private function assertDestinationsAreFree(Collection $others): void
    {
        $taken = $others
            ->flatMap(fn (ShippingTierOffer $offer): Collection => $offer->destinations)
            ->map(fn (ShippingTierOfferDestination $destination): string => $destination->destinationKey());

        foreach ($this->data->destinations as $destination) {
            $key = $destination->key();
            if ($taken->contains($key)) {
                throw new ValidationException("The destination {$key} already belongs to another offer of this tier");
            }
        }
    }

    private function assertRegionsMatchPricing(): void
    {
        $priceCurrencies = $this->priceCurrencies();

        foreach ($this->regions() as $region) {
            $currency = strtoupper((string) $region->currency?->code);

            if ($this->data->pricingMode === ShippingTierPricingModeEnum::FIXED
                && ! in_array($currency, $priceCurrencies, true)) {
                throw new ValidationException(
                    'Region ' . $region->name . ' sells in ' . $currency . ': add a fixed price in that currency'
                );
            }

            if ($this->data->pricingMode === ShippingTierPricingModeEnum::CARRIER_PLUS
                && $this->data->markupAmount !== null
                && $this->data->markupCurrency !== $currency) {
                throw new ValidationException(
                    'Region ' . $region->name . ' sells in ' . $currency . ': markup_currency must match'
                );
            }
        }
    }
}
