<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class AcceptShippingTierOfferMarginRiskAction
{
    public function __construct(protected ShippingTierOffer $offer)
    {
    }

    public function execute(): ShippingTierOffer
    {
        return DB::connection('commerce')->transaction(function (): ShippingTierOffer {
            $offer = ShippingTierOffer::query()->lockForUpdate()->findOrFail($this->offer->getId());

            if (! $offer->has_margin_alert) {
                throw new ValidationException('This offer has no open margin alert to accept');
            }

            foreach (ShippingMarginSourceEnum::cases() as $source) {
                $state = $offer->marginState($source);

                if ($state->isOpen()) {
                    $offer->setMarginState($source, $state->accept());
                }
            }

            $offer->saveOrFail();

            return $offer;
        });
    }
}
