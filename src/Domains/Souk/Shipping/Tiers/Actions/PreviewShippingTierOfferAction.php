<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Contracts\CompanyInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Locations\Models\Countries;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\Actions\BuildShipmentRequestAction;
use Kanvas\Souk\Shipping\Actions\GetShippingQuotesAction;
use Kanvas\Souk\Shipping\DataTransferObject\Parcel;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOfferPreview;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPricing;
use Spatie\LaravelData\DataCollection;

class PreviewShippingTierOfferAction
{
    public function __construct(
        protected Apps $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected ShippingTierPricing $pricing,
        protected array $services,
        protected float $referenceWeight,
        protected ShippingDestination $destination,
    ) {
    }

    public function execute(): ShippingTierOfferPreview
    {
        ValidateShippingTierOfferAction::assertValidReferenceWeight($this->referenceWeight);

        $services = $this->validatedServices();
        $quotes = new GetShippingQuotesAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            request: $this->buildRequest(),
            onlyProviders: ShippingServiceKey::providersOf($services),
        )->execute();

        $quotesByService = [];

        foreach ($services as $service) {
            $quotesByService[$service] = $this->quoteOf($quotes, $service);
        }

        return new ShippingTierOfferPreview(
            quotesByService: $quotesByService,
            currency: (string) $this->region->currency?->code,
            choice: new ChooseShippingTierQuoteAction($quotes, $services, $this->pricing)->execute(),
        );
    }

    private function validatedServices(): array
    {
        ValidateShippingTierOfferAction::assertValidServices($this->services);

        return ShippingServiceKey::normalize($this->services);
    }

    private function quoteOf(array $quotes, string $service): ?ShippingQuote
    {
        $key = strtolower($service);

        foreach ($quotes as $quote) {
            if ($quote->provider !== ShippingQuote::FREE && ShippingServiceKey::ofQuote($quote) === $key) {
                return $quote;
            }
        }

        return null;
    }

    private function buildRequest(): ShipmentRequest
    {
        $country = Countries::query()->where('code', strtolower($this->destination->countryCode))->first();

        if ($country === null) {
            throw new ValidationException('Unknown destination country');
        }

        $this->destination->assertHasCity();

        return new ShipmentRequest(
            destinationCountry: $country,
            parcels: new DataCollection(
                Parcel::class,
                [BuildShipmentRequestAction::parcelFor($this->app, $this->referenceWeight)]
            ),
            destinationCity: $this->destination->city,
            destinationPostalCode: $this->destination->postalCode,
        );
    }
}
