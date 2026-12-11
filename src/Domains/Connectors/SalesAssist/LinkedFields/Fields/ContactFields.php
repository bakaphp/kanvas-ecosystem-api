<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\Str;
use ErrorException;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum as EleadCustomFieldEnum;
use Kanvas\Connectors\OCR\DataTransferObjects\DriversLicense;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\SalesAssist\Enums\PeopleCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum as VinSolutionCustomFieldEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Address;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Locations\Models\States;
use TypeError;

/**
 * `contact.dob` is not built here: the PDF takes it from the prefill only.
 */
class ContactFields extends FieldSection
{
    public function fields(): array
    {
        $people = $this->source->lead->people;
        $address = $people?->getDefaultAddress();
        $leadLicense = $this->source->arrayField(LeadCustomFieldEnum::DRIVERS_LICENSE->value);
        $license = $leadLicense !== [] ? $leadLicense : $this->scannedLicense($people);
        $phone = $people?->getPriorityContact(ContactTypeEnum::CELLPHONE, ContactTypeEnum::PHONE)?->value;

        return [
            'contact.id' => $people?->getId(),
            'contact.name' => $people?->name,
            'contact.print-name' => $people?->name,
            'contact.firstname' => $people?->firstname,
            'contact.middlename' => $people?->middlename,
            'contact.lastname' => $people?->lastname,
            'contact.dob_new_format' => $this->formatDate($people?->dob, 'm-d-Y'),
            'contact.cell_phone' => $phone,
            'contact.phone' => $phone,
            'contact.email' => $people?->getPriorityContact(ContactTypeEnum::EMAIL)?->value,
            'contact.address.address' => $address?->address,
            'contact.address.address_2' => $address?->address_2,
            'contact.address.city' => $this->city($address),
            'contact.address.state' => $this->stateName($address?->state),
            'contact.address.zip' => $address?->zip,
            'contact.address.po_box' => $this->pdfOrNull('contact.address.po_box'),
            'contact.address.po_box_2' => $this->pdfOrNull('contact.address.po_box_2'),
            'contact.license' => $this->filledOrNull($license['license'] ?? null)
                ?? $this->source->pdf('contact.license'),
            'contact.license_state' => $this->filledOrNull($license['state'] ?? null)
                ?? $this->source->pdf('contact.license_state'),
            'contact.license_exp_date' => $this->source->pdf('contact.license_exp_date')
                ?? $this->licenseExpirationDate($leadLicense),
            'contact.ssn' => $this->pdfOrNull('contact.ssn'),
            'contact.external.id' => (string) (
                $people?->get(VinSolutionCustomFieldEnum::CONTACT->value)
                    ?: ($people?->get(EleadCustomFieldEnum::CUSTOMER_ID->value) ?? '')
            ),
        ];
    }

    /**
     * The person's OCR scan, for a lead that has no licence of its own.
     *
     * @return array{license?: string, state?: string}
     */
    private function scannedLicense(?People $people): array
    {
        $scan = $people?->get(PeopleCustomFieldEnum::DRIVERS_LICENSE->value);

        if (empty($scan) || ! is_array($scan)) {
            return [];
        }

        try {
            $scanned = DriversLicense::fromArray($scan);
        } catch (ErrorException|TypeError) {
            return [];
        }

        return ['license' => $scanned->documentNumber, 'state' => $scanned->state];
    }

    private function licenseExpirationDate(array $license): ?string
    {
        $expires = $license['exp_date'] ?? $license['expDate'] ?? null;

        if (! is_array($expires) || ! isset($expires['year'], $expires['month'], $expires['day'])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $expires['year'], $expires['month'], $expires['day']);
    }

    /**
     * A blank city is taken from the credit application's housing section.
     */
    private function city(?Address $address): ?string
    {
        $creditApp = $this->source->arrayField(ActionEnum::CREDIT_APP_CUSTOM_FIELD->value);
        $city = Str::trimToNull((string) $address?->city) ?? ($creditApp['housing']['city']['name'] ?? null);

        return is_string($city) && ! is_numeric($city) ? $city : null;
    }

    /**
     * The PDF wants the state's name; a code with no match leaves it blank.
     */
    private function stateName(?string $state): ?string
    {
        if ($state === null || $state === '') {
            return null;
        }

        if (is_numeric($state)) {
            return $state;
        }

        return Str::trimToNull((string) States::query()->where('code', $state)->value('name'));
    }
}
