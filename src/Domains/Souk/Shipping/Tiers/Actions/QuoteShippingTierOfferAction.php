<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Kanvas\Regions\Models\Regions;
use Kanvas\Regions\Services\RegionResolutionService;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierDestinationTypeEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class QuoteShippingTierOfferAction
{
    public function __construct(protected ShippingTierOffer $offer)
    {
    }

    public function execute(): array
    {
        $region = $this->region();

        if ($region === null) {
            return [];
        }

        $previews = [];

        foreach ($this->destinations() as $destination) {
            $previews[$destination->countryCode] = new PreviewShippingTierOfferAction(
                app: $this->offer->app,
                company: $this->offer->company,
                region: $region,
                pricing: $this->offer->pricing(),
                services: $this->offer->services,
                referenceWeight: (float) $this->offer->reference_weight,
                destination: $destination,
            )->execute();
        }

        return $previews;
    }

    private function destinations(): array
    {
        if ($this->offer->reference_destination !== null) {
            return [ShippingDestination::forInput($this->offer->reference_destination)];
        }

        return $this->offer->destinations
            ->where('type', ShippingTierDestinationTypeEnum::COUNTRY->value)
            ->map(fn ($destination): ShippingDestination => new ShippingDestination(countryCode: $destination->value))
            ->values()
            ->all();
    }

    private function region(): ?Regions
    {
        $resolver = new RegionResolutionService($this->offer->app);
        $regions = $resolver->visibleTo($this->offer->company)
            ->with('currency')
            ->orderByDesc('companies_id')
            ->orderBy('id')
            ->get()
            ->filter(
                fn (Regions $region): bool => strcasecmp(
                    (string) $region->currency?->code,
                    (string) $this->offer->min_margin_currency
                ) === 0
            );

        $preferredIds = [
            ...$this->offer->destinations
                ->where('type', ShippingTierDestinationTypeEnum::REGION->value)
                ->map(fn ($destination): int => (int) $destination->value)
                ->all(),
            $resolver->forCompany($this->offer->company)?->getId(),
        ];

        foreach ($preferredIds as $id) {
            $region = $regions->first(fn (Regions $region): bool => $region->getId() === $id);

            if ($region !== null) {
                return $region;
            }
        }

        return $regions->first();
    }
}
