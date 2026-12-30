<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class DeleteShippingTierAction
{
    public function __construct(protected readonly ShippingTier $tier)
    {
    }

    public function execute(): bool
    {
        return DB::connection('commerce')->transaction(function (): bool {
            ShippingTier::lockOrFail($this->tier->getId());

            return (bool) $this->tier->delete();
        });
    }
}
