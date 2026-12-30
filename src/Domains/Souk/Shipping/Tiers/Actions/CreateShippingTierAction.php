<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class CreateShippingTierAction
{
    public function __construct(protected readonly ShippingTierData $data)
    {
    }

    public function execute(): ShippingTier
    {
        return Cache::lock(ValidateShippingTierAction::lockKey($this->data), 10)
            ->block(5, fn (): ShippingTier => $this->create());
    }

    private function create(): ShippingTier
    {
        return DB::connection('commerce')->transaction(function (): ShippingTier {
            new ValidateShippingTierAction($this->data)->execute();

            $tier = new ShippingTier();
            $tier->apps_id = $this->data->app->getId();
            $tier->companies_id = $this->data->company->getId();
            $tier->users_id = $this->data->user->getId();
            $tier->code = $this->data->code;
            $tier->name = $this->data->name;
            $tier->position = $this->data->position;
            $tier->is_active = $this->data->isActive;
            $tier->saveOrFail();

            return $tier;
        });
    }
}
