<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Locations\Models\Countries;
use Kanvas\Souk\Orders\Models\Order;

class ShippingRecipient
{
    final public function __construct(
        public readonly ?string $fullName,
        public readonly ?string $phone,
        public readonly ?string $email,
        public readonly ?string $addressLine1,
        public readonly ?string $addressLine2,
        public readonly ?string $city,
        public readonly ?string $postalCode,
        public readonly ?string $countryCode,
        public readonly ?string $state = null,
        public readonly ?string $county = null,
    ) {
    }

    public static function fromOrder(Order $order): static
    {
        $address = $order->shippingAddress;
        $country = $address?->countries_id ? Countries::find($address->countries_id) : null;

        return new static(
            fullName: Str::trimToNull($order->people?->name),
            phone: Str::trimToNull($order->getPhone()),
            email: Str::trimToNull($order->getEmail()),
            addressLine1: Str::trimToNull($address?->address),
            addressLine2: Str::trimToNull($address?->address_2),
            city: Str::trimToNull($address?->city),
            postalCode: Str::trimToNull($address?->zip),
            countryCode: $country === null ? null : strtoupper($country->code),
            state: Str::trimToNull($address?->state),
            county: Str::trimToNull($address?->county),
        );
    }
}
