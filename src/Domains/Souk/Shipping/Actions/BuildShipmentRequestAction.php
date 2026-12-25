<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Actions;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Locations\Models\Countries;
use Kanvas\Souk\Shipping\DataTransferObject\Parcel;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Enums\ConfigurationEnum;
use Kanvas\Souk\Shipping\Restrictions\CheckShippingRestrictionsAction;
use Spatie\LaravelData\DataCollection;
use Wearepixel\Cart\Cart;

class BuildShipmentRequestAction
{
    public const float MISSING_WEIGHT = 0.1;

    private array $variants = [];

    public function __construct(
        protected Apps $app,
        protected Cart $cart,
        protected ?ShippingDestination $destination = null,
        protected ?People $people = null,
    ) {
    }

    public function execute(): ?ShipmentRequest
    {
        $weight = $this->totalWeight();
        $resolved = $this->resolveDestination();

        if ($weight === null || $resolved === null) {
            return null;
        }

        [$destination, $country] = $resolved;

        new CheckShippingRestrictionsAction($this->variants, $destination)->assertAllowed();

        return new ShipmentRequest(
            destinationCountry: $country,
            parcels: new DataCollection(Parcel::class, [self::parcelFor($this->app, $weight)]),
            destinationCity: $destination->city,
            destinationPostalCode: $destination->postalCode,
            variants: $this->variants,
        );
    }

    public static function shippableWeight(Variants $variant): float
    {
        $weight = (float) $variant->weight;

        return $weight > 0 ? $weight : self::MISSING_WEIGHT;
    }

    protected function findVariant(int|string $id): Variants
    {
        return Variants::getById($id, $this->app);
    }

    private function totalWeight(): ?float
    {
        $items = $this->cart->getContent();

        if ($items->isEmpty()) {
            return null;
        }

        $total = 0.0;
        $this->variants = [];

        foreach ($items as $item) {
            $variant = $this->findVariant($item['id']);
            $this->variants[] = $variant;
            $total += self::shippableWeight($variant) * (float) $item['quantity'];
        }

        return round($total, 3);
    }

    private function resolveDestination(): ?array
    {
        if ($this->destination !== null) {
            return $this->withCountry($this->destination);
        }

        return $this->destinationFromDefaultAddress() ?? $this->fallbackDestination();
    }

    private function destinationFromDefaultAddress(): ?array
    {
        $address = $this->people?->getDefaultAddress();
        $country = $address?->countries_id ? Countries::find($address->countries_id) : null;

        if ($address === null || $country === null) {
            return null;
        }

        return [
            new ShippingDestination(
                countryCode: $country->code,
                city: Str::trimToNull($address->city),
                postalCode: Str::trimToNull($address->zip),
                state: Str::trimToNull($address->state),
            ),
            $country,
        ];
    }

    private function fallbackDestination(): ?array
    {
        $countryCode = Str::trimmedStringOrNull($this->app->get(ConfigurationEnum::FALLBACK_DESTINATION_COUNTRY->value));

        return $countryCode === null ? null : $this->withCountry(new ShippingDestination(countryCode: $countryCode));
    }

    private function withCountry(ShippingDestination $destination): ?array
    {
        $code = Str::trimToNull($destination->countryCode);
        $country = $code === null ? null : Countries::query()->where('code', strtolower($code))->first();

        return $country === null ? null : [$destination, $country];
    }

    public static function parcelFor(Apps $app, float $weight): Parcel
    {
        $box = $app->get(ConfigurationEnum::DEFAULT_BOX_CM->value);

        if (! is_array($box)) {
            return new Parcel(weight: $weight);
        }

        return new Parcel(
            weight: $weight,
            lengthCm: isset($box['length']) ? (float) $box['length'] : null,
            widthCm: isset($box['width']) ? (float) $box['width'] : null,
            heightCm: isset($box['height']) ? (float) $box['height'] : null,
        );
    }
}
