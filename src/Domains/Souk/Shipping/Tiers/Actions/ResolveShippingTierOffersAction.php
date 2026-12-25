<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Collection;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierDestinationTypeEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferDestination;

class ResolveShippingTierOffersAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected ShippingDestination $destination,
        protected Regions $region,
    ) {
    }

    public function execute(): array
    {
        $tiers = ShippingTier::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->where('is_active', 1)
            ->with(['offers' => fn ($query) => $query->notDeleted(), 'offers.destinations', 'offers.prices'])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $offers = [];

        foreach ($tiers as $tier) {
            $offer = $this->offerFor($tier->offers);

            if ($offer !== null) {
                $offer->setRelation('tier', $tier);
                $offers[] = $offer;
            }
        }

        return $offers;
    }

    private function offerFor(Collection $offers): ?ShippingTierOffer
    {
        $country = strtoupper($this->destination->countryCode);

        return $this->matching($offers, ShippingTierDestinationTypeEnum::COUNTRY, $country)
            ?? $this->matching($offers, ShippingTierDestinationTypeEnum::REGION, (string) $this->region->getId())
            ?? $offers->first(fn (ShippingTierOffer $offer): bool => $offer->is_default);
    }

    private function matching(
        Collection $offers,
        ShippingTierDestinationTypeEnum $type,
        string $value
    ): ?ShippingTierOffer {
        return $offers->first(
            fn (ShippingTierOffer $offer): bool => $offer->destinations->contains(
                fn (ShippingTierOfferDestination $destination): bool => $destination->type === $type->value
                    && $destination->value === $value
            )
        );
    }
}
