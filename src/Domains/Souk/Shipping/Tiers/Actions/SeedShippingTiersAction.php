<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class SeedShippingTiersAction
{
    public const array DEFAULT_TIERS = [
        'standard' => ['name' => 'Standard', 'position' => 1],
        'express' => ['name' => 'Express', 'position' => 2],
    ];

    public function __construct(
        protected Apps $app,
        protected Companies $company,
    ) {
    }

    public function execute(): array
    {
        $tiers = [];

        foreach (self::DEFAULT_TIERS as $code => $definition) {
            $tiers[] = ShippingTier::findByCode($this->app->getId(), $this->company->getId(), $code)
                ?? new CreateShippingTierAction(
                    new ShippingTierData(
                        app: $this->app,
                        company: $this->company,
                        user: $this->company->user,
                        code: $code,
                        name: $definition['name'],
                        position: $definition['position'],
                    )
                )->execute();
        }

        return $tiers;
    }
}
