<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\DataTransferObject;

use Kanvas\Souk\Shipping\DataTransferObject\ShippingRecipient;

class Consignee extends ShippingRecipient
{
    public function missingFields(): array
    {
        $required = [
            'name' => $this->fullName,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->addressLine1,
            'city' => $this->city,
            'country' => $this->countryCode,
        ];

        return array_keys(array_filter($required, fn (?string $value): bool => $value === null));
    }

    public function toPayload(): array
    {
        return [
            'postalAddress' => [
                'postalCode' => (string) $this->postalCode,
                ...array_filter([
                    'cityName' => $this->city,
                    'countryCode' => $this->countryCode,
                    'provinceName' => $this->state,
                    'addressLine1' => $this->addressLine1,
                    'addressLine2' => $this->addressLine2,
                ]),
            ],
            'contactInformation' => [
                'email' => $this->email,
                'phone' => $this->phone,
                'companyName' => $this->fullName,
                'fullName' => $this->fullName,
            ],
        ];
    }
}
