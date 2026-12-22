<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class CreateShippingTierOfferAction
{
    public function __construct(
        protected readonly ShippingTierOfferData $data,
    ) {
    }

    public function execute(): ShippingTierOffer
    {
        new ValidateShippingTierOfferAction($this->data)->execute();

        $offer = DB::connection('commerce')->transaction(function (): ShippingTierOffer {
            $offer = new ShippingTierOffer();
            $offer->apps_id = $this->data->app->getId();
            $offer->companies_id = $this->data->company->getId();
            $offer->users_id = $this->data->user->getId();
            $offer->shipping_tiers_id = $this->data->tier->getId();
            $this->fill($offer);
            $offer->saveOrFail();

            new SyncShippingTierOfferChildrenAction($offer, $this->data)->execute();

            return $offer;
        });

        return $offer->load(['tier', 'destinations', 'prices']);
    }

    private function fill(ShippingTierOffer $offer): void
    {
        $offer->services = $this->data->normalizedServices();
        $offer->pricing_mode = $this->data->pricingMode->value;
        $offer->markup_percent = $this->data->markupPercent;
        $offer->markup_amount = $this->data->markupAmount;
        $offer->markup_currency = $this->data->markupCurrency;
        $offer->reference_weight = $this->data->referenceWeight;
        $offer->is_default = $this->data->isDefault;
    }
}
