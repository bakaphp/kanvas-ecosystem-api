<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class UpdateShippingTierOfferAction
{
    public function __construct(
        protected readonly ShippingTierOffer $offer,
        protected readonly ShippingTierOfferData $data,
    ) {
    }

    public function execute(): ShippingTierOffer
    {
        DB::connection('commerce')->transaction(function (): void {
            $this->data->tier->lockOffers();
            new ValidateShippingTierOfferAction($this->data, $this->offer)->execute();

            $this->offer->fill($this->data->toOfferAttributes());
            $this->offer->saveOrFail();

            new SyncShippingTierOfferChildrenAction($this->offer, $this->data)->execute();
        });

        return $this->offer->refresh()->load(['tier', 'destinations', 'prices']);
    }
}
