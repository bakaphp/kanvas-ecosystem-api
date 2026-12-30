<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Kanvas\Connectors\Dhl\Providers\DhlShippingProvider;
use Kanvas\Connectors\Domex\Providers\DomexShippingProvider;
use Kanvas\Souk\Shipping\Providers\ShippingProviderFactory;
use Override;

class ShippingProviderServiceProvider extends ServiceProvider
{
    #[Override]
    public function register()
    {
        $this->app->instance(
            ShippingProviderFactory::API_PROVIDER_NAMES,
            [DhlShippingProvider::NAME, DomexShippingProvider::NAME]
        );
        $this->app->instance(ShippingProviderFactory::UNPRICED_PROVIDER_NAMES, [DomexShippingProvider::NAME]);

        $this->app->bind(
            'shipping_provider.' . DhlShippingProvider::NAME,
            fn ($app, array $params): DhlShippingProvider => new DhlShippingProvider($params['app'], $params['company'])
        );
        $this->app->bind(
            'shipping_provider.' . DomexShippingProvider::NAME,
            fn ($app, array $params): DomexShippingProvider => new DomexShippingProvider(
                $params['app'],
                $params['company']
            )
        );
    }
}
