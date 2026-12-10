<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\AddressParser;

class RooftopFields extends FieldSection
{
    public function fields(): array
    {
        $company = $this->source->lead->company;
        $branch = $this->source->lead->branch;
        $address = AddressParser::parse((string) ($branch?->address ?? $company->address)) ?? [];
        $vinEtch = (string) ($company->get('VIN_ETCH_SERVICE') ?? '');
        $vinEtchValue = (string) ($company->get('VIN_ETCH_VALUE') ?? '');

        return [
            'company.name' => $company->name,
            'company.rooftop' => $branch?->name ?? '',
            'rooftop.address.address' => $address['address'] ?? null,
            'rooftop.address.city' => $address['city'] ?? null,
            'rooftop.address.state' => $address['state'] ?? null,
            'rooftop.address.state_abbr' => $address['state'] ?? null,
            'rooftop.address.zip' => $address['zipcode'] ?? null,
            'rooftop.phone' => $company->phone,
            'contact.business_phone_number' => $company->phone,
            'rooftop.bac-code' => $company->get('dealer_bac_code'),
            'rooftop.license-number' => $this->filledOrNull($company->get('license_number')),
            'rooftop.conveyance-fee' => $this->source->conveyanceFee(),
            'rooftop.registration-fees' => (string) (
                $this->source->signDocs()['rooftop-registration-fees'] ?? $company->get('REGISTRATION_FEES') ?? '0'
            ),
            'prefill.vin-etch' => ! empty($vinEtch) ? ucfirst($vinEtch) : '0.00',
            'prefill.vin-etch-value' => ! empty($vinEtchValue) ? $vinEtchValue : '0.00',
        ];
    }
}
