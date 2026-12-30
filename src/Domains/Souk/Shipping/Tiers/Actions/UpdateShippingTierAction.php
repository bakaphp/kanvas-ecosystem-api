<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class UpdateShippingTierAction
{
    public function __construct(protected readonly ShippingTier $tier, protected readonly ShippingTierData $data)
    {
    }

    public function execute(): ShippingTier
    {
        return Cache::lock(ValidateShippingTierAction::lockKey($this->data), 10)
            ->block(5, fn (): ShippingTier => $this->update());
    }

    private function update(): ShippingTier
    {
        new ValidateShippingTierAction($this->data, $this->tier)->execute();

        DB::connection('commerce')->transaction(function (): void {
            $this->tier->code = $this->data->code;
            $this->tier->name = $this->data->name;
            $this->tier->position = $this->data->position;
            $this->tier->is_active = $this->data->isActive;
            $this->tier->saveOrFail();
        });

        return $this->tier->refresh();
    }
}
