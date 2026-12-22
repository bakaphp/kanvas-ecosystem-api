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
        new ValidateShippingTierOfferAction($this->data, $this->offer)->execute();

        DB::connection('commerce')->transaction(function (): void {
            $this->offer->services = $this->data->normalizedServices();
            $this->offer->pricing_mode = $this->data->pricingMode->value;
            $this->offer->markup_percent = $this->data->markupPercent;
            $this->offer->markup_amount = $this->data->markupAmount;
            $this->offer->markup_currency = $this->data->markupCurrency;
            $this->offer->reference_weight = $this->data->referenceWeight;
            $this->offer->is_default = $this->data->isDefault;
            $this->offer->saveOrFail();

            new SyncShippingTierOfferChildrenAction($this->offer, $this->data)->execute();
        });

        return $this->offer->refresh()->load(['tier', 'destinations', 'prices']);
    }
}
