<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class DeleteShippingTierOfferAction
{
    public function __construct(
        protected readonly ShippingTierOffer $offer,
    ) {
    }

    public function execute(): bool
    {
        return DB::connection('commerce')->transaction(fn (): bool => (bool) $this->offer->delete());
    }
}
