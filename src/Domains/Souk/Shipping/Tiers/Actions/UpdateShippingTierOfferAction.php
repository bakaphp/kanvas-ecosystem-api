<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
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
            ShippingTier::lockOrFail($this->data->tier->getId());

            if (ShippingTierOffer::query()->whereKey($this->offer->getId())->doesntExist()) {
                throw new ValidationException('This shipping tier offer no longer exists');
            }

            new ValidateShippingTierOfferAction($this->data, $this->offer)->execute();

            $before = $this->offer->marginFingerprint();
            $this->offer->fill($this->data->toOfferAttributes());
            $this->offer->saveOrFail();

            new SyncShippingTierOfferChildrenAction($this->offer, $this->data)->execute();

            if ($this->offer->refresh()->marginFingerprint() != $before) {
                $this->offer->resetMarginTracking();
                $this->offer->saveOrFail();
            }
        });

        return $this->offer->refresh()->load(['tier', 'destinations', 'prices']);
    }
}
