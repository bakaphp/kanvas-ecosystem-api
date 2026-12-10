<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Actions;

use Baka\Support\Str;
use Kanvas\Guild\Customers\DataTransferObject\Address as AddressData;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Locations\Models\States;

/**
 * Staff correct the buyer's name, phone, email and address in the PDF editor; those corrections
 * belong on the person, not only on the form. Each edits the record the linked fields read it from,
 * so a phone fix does not leave the old number first in line.
 */
class UpdatePersonFromLinkedFieldsAction
{
    public function __construct(
        private readonly People $people,
        private readonly array $fields,
    ) {
    }

    public function execute(): People
    {
        $name = $this->value('contact.name');
        $phone = $this->value('contact.phone');
        $email = $this->value('contact.email');

        if ($name !== null) {
            $this->people->name = $name;
            $this->people->saveOrFail();
        }

        if ($phone !== null) {
            $this->replaceOr(
                $this->people->getPriorityContact(ContactTypeEnum::CELLPHONE, ContactTypeEnum::PHONE),
                $phone,
                fn () => $this->people->addCellPhone($phone)
            );
        }

        if ($email !== null) {
            $this->replaceOr(
                $this->people->getPriorityContact(ContactTypeEnum::EMAIL),
                $email,
                fn () => $this->people->addEmail($email)
            );
        }

        $this->updateAddress();

        return $this->people;
    }

    private function updateAddress(): void
    {
        $street = $this->value('contact.address.address');

        if ($street === null) {
            return;
        }

        $this->people->replaceDefaultAddress(new AddressData(
            address: $street,
            address_2: $this->value('contact.address.address_2'),
            city: $this->value('contact.address.city'),
            state: $this->stateCode($this->value('contact.address.state')),
            zip: $this->value('contact.address.zip'),
            is_default: true,
        ));
    }

    /**
     * The form shows the state's name; the address keeps the code it had.
     */
    private function stateCode(?string $state): ?string
    {
        if ($state === null) {
            return null;
        }

        return States::query()->where('name', $state)->value('code') ?? $state;
    }

    private function replaceOr(?Contact $contact, string $value, callable $add): void
    {
        if ($contact === null) {
            $add();

            return;
        }

        $contact->value = $value;
        $contact->saveOrFail();
    }

    private function value(string $key): ?string
    {
        $value = $this->fields[$key] ?? null;

        return is_scalar($value) ? Str::trimToNull((string) $value) : null;
    }
}
