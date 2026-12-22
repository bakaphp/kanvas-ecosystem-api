<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\Actions\GetShippingQuotesAction;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierQuote;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class GetShippingTierQuotesAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected ShipmentRequest $request,
        protected ShippingDestination $destination,
    ) {
    }

    public function execute(): array
    {
        $offers = new ResolveShippingTierOffersAction(
            app: $this->app,
            company: $this->company,
            destination: $this->destination,
            region: $this->region,
        )->execute();

        if ($offers === []) {
            return [];
        }

        $quotes = new GetShippingQuotesAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            request: $this->request,
            onlyProviders: ShippingServiceKey::providersOf(
                array_merge(...array_map(fn (ShippingTierOffer $offer): array => $offer->services, $offers))
            ),
        )->execute();

        $tierQuotes = [];

        foreach ($offers as $offer) {
            $choice = new ChooseShippingTierQuoteAction(
                quotes: $quotes,
                services: $offer->services,
                pricing: $offer->pricing(),
            )->execute();

            if ($choice !== null) {
                $tierQuotes[] = new ShippingTierQuote(
                    tier: $offer->tier,
                    offer: $offer,
                    quote: $choice->quote,
                    customerAmount: $choice->customerAmount,
                );
            }
        }

        return $tierQuotes;
    }
}
