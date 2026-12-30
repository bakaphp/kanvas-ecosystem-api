<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Souk\Shipping\Contracts\ShippingServiceCatalogInterface;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class ListShippingServicesAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
    ) {
    }

    public function execute(): array
    {
        $services = [];

        foreach (ShippingProviderFactory::forCompany($this->app, $this->company) as $provider) {
            if (! $provider instanceof ShippingServiceCatalogInterface) {
                continue;
            }

            foreach ($provider->services() as $service) {
                if (ShippingService::isValidCode($service->code())) {
                    $services[$service->code()] ??= $service;
                }
            }
        }

        foreach ($this->tierServices() as $service) {
            $services[$service->code()] ??= $service;
        }

        return array_values($services);
    }

    private function tierServices(): array
    {
        return ShippingTier::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->where('is_active', 1)
            ->orderBy('position')
            ->get(['code', 'name'])
            ->map(fn (ShippingTier $tier): ShippingService => new ShippingService(
                provider: ShippingServiceKey::TIER_PROVIDER,
                serviceCode: $tier->code,
                serviceName: $tier->name,
            ))
            ->all();
    }
}
