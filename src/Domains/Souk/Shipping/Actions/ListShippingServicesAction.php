<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Souk\Shipping\Contracts\ShippingServiceCatalogInterface;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingService;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;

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

        return array_values($services);
    }
}
