<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierDestination;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPrice;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferDestination;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOfferPrice;

class SyncShippingTierOfferChildrenAction
{
    public function __construct(
        protected ShippingTierOffer $offer,
        protected ShippingTierOfferData $data,
    ) {
    }

    public function execute(): void
    {
        $this->syncDestinations();
        $this->syncPrices();

        $this->offer->unsetRelation('destinations');
        $this->offer->unsetRelation('prices');
    }

    private function syncDestinations(): void
    {
        $existing = $this->offer->destinations()->get()->keyBy(
            fn (ShippingTierOfferDestination $row): string => $row->destinationKey()
        );
        $wanted = collect($this->data->destinations)->keyBy(
            fn (ShippingTierDestination $destination): string => $destination->key()
        );

        $existing->diffKeys($wanted)->each(fn (ShippingTierOfferDestination $row): bool => (bool) $row->delete());

        $wanted->diffKeys($existing)->each(function (ShippingTierDestination $destination): void {
            $row = new ShippingTierOfferDestination();
            $this->stamp($row);
            $row->type = $destination->type->value;
            $row->value = $destination->value;
            $row->saveOrFail();
        });
    }

    private function syncPrices(): void
    {
        $existing = $this->offer->prices()->get()->keyBy(
            fn (ShippingTierOfferPrice $row): string => strtoupper($row->currency)
        );
        $wanted = collect($this->data->prices)->keyBy(
            fn (ShippingTierPrice $price): string => $price->currency
        );

        $existing->diffKeys($wanted)->each(fn (ShippingTierOfferPrice $row): bool => (bool) $row->delete());

        $wanted->each(function (ShippingTierPrice $price, string $currency) use ($existing): void {
            $row = $existing->get($currency) ?? new ShippingTierOfferPrice();
            $this->stamp($row);
            $row->currency = $currency;
            $row->amount = $price->amount;
            $row->saveOrFail();
        });
    }

    private function stamp(ShippingTierOfferDestination|ShippingTierOfferPrice $row): void
    {
        $row->shipping_tier_offers_id = $this->offer->getId();
        $row->apps_id = $this->offer->apps_id;
        $row->companies_id = $this->offer->companies_id;
        $row->users_id = $this->data->user->getId();
    }
}
