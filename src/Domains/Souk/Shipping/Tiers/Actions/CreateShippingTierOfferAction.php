<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class CreateShippingTierOfferAction
{
    public function __construct(protected readonly ShippingTierOfferData $data)
    {
    }

    public function execute(): ShippingTierOffer
    {
        $offer = DB::connection('commerce')->transaction(function (): ShippingTierOffer {
            ShippingTier::lockOrFail($this->data->tier->getId());
            new ValidateShippingTierOfferAction($this->data)->execute();

            $offer = new ShippingTierOffer();
            $offer->apps_id = $this->data->app->getId();
            $offer->companies_id = $this->data->company->getId();
            $offer->users_id = $this->data->user->getId();
            $offer->shipping_tiers_id = $this->data->tier->getId();
            $offer->fill($this->data->toOfferAttributes());
            $offer->saveOrFail();

            new SyncShippingTierOfferChildrenAction($offer, $this->data)->execute();

            return $offer;
        });

        return $offer->load(['tier', 'destinations', 'prices']);
    }
}
