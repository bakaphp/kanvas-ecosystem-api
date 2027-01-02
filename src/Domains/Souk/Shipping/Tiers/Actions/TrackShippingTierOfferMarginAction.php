<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingMarginObservation;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class TrackShippingTierOfferMarginAction
{
    public function __construct(
        protected ShippingTierOffer $offer,
        protected ShippingMarginSourceEnum $source,
        protected ShippingMarginObservation $observation,
    ) {
    }

    public function execute(): bool
    {
        return DB::connection('commerce')->transaction(function (): bool {
            $offer = ShippingTierOffer::query()->lockForUpdate()->findOrFail($this->offer->getId());

            if ($offer->min_margin === null) {
                return false;
            }

            $previous = $offer->marginState($this->source);
            $current = $previous->observe(
                source: $this->source,
                observation: $this->observation,
                minimum: (float) $offer->min_margin,
            );

            $offer->setMarginState($this->source, $current);
            $offer->saveOrFail();

            return $current->raisedSince($previous);
        });
    }
}
