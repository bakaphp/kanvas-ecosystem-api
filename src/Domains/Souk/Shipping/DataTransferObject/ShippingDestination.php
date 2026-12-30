<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Locations\Models\Countries;
use Spatie\LaravelData\Data;

class ShippingDestination extends Data
{
    public function __construct(
        public readonly string $countryCode,
        public readonly ?string $city = null,
        public readonly ?string $postalCode = null,
        public readonly ?string $state = null,
    ) {
    }

    public static function forInput(array $input): self
    {
        return new self(
            countryCode: (string) ($input['country'] ?? ''),
            city: Str::trimToNull($input['city'] ?? null),
            postalCode: Str::trimToNull($input['postal_code'] ?? null),
            state: Str::trimToNull($input['state'] ?? null),
        );
    }

    public static function forAddress(Address $address, string $fallbackCountryCode, ?int $countryId = null): self
    {
        $country = Str::trimToNull($address->country);
        $countryCode = $countryId === null ? null : Countries::find($countryId)?->code;
        $countryCode ??= $country === null
            ? $fallbackCountryCode
            : (Countries::findByCodeOrName($country)?->code ?? $country);

        return self::forInput([
            'country' => strtoupper($countryCode),
            'city' => $address->city,
            'postal_code' => $address->zip,
            'state' => $address->state,
        ]);
    }

    public function toInput(): array
    {
        return [
            'country' => $this->countryCode,
            'city' => $this->city,
            'postal_code' => $this->postalCode,
            'state' => $this->state,
        ];
    }
}
