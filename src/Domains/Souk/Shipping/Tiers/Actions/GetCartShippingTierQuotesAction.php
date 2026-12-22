<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Contracts\CompanyInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\Actions\BuildShipmentRequestAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Wearepixel\Cart\Cart;

class GetCartShippingTierQuotesAction
{
    public function __construct(
        protected Apps $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected Cart $cart,
        protected ShippingDestination $destination,
    ) {
    }

    public function execute(): array
    {
        $request = new BuildShipmentRequestAction(
            app: $this->app,
            cart: $this->cart,
            destination: $this->destination,
        )->execute();

        if ($request === null) {
            return [];
        }

        $tierQuotes = new GetShippingTierQuotesAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            request: $request,
            destination: $this->destination,
        )->execute();

        return new ApplyFreeShippingToTierQuotesAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            cart: $this->cart,
            destination: $this->destination,
            request: $request,
            tierQuotes: $tierQuotes,
        )->execute();
    }
}
