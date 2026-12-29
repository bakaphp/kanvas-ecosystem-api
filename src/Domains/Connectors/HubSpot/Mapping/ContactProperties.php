<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Mapping;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;

/**
 * People ↔ HubSpot contact properties.
 *
 * A HubSpot contact has one email, one phone and one mobile; a person can have several of each. The
 * one synced is the person's oldest of that type (its slot), and the address is the person's default
 * one. Both directions read and write those slots only, so a person's other contacts stay Kanvas's.
 */
final class ContactProperties
{
    public const array NAMES = [
        'firstname',
        'lastname',
        'email',
        'phone',
        'mobilephone',
        'address',
        'city',
        'state',
        'zip',
    ];

    public const array CONTACT_TYPES = [
        'email' => ContactTypeEnum::EMAIL,
        'phone' => ContactTypeEnum::PHONE,
        'mobilephone' => ContactTypeEnum::CELLPHONE,
    ];

    public const array ADDRESS = ['address', 'city', 'state', 'zip'];

    /**
     * @return array<string, string>
     */
    public static function fromPeople(People $people): array
    {
        $address = $people->getDefaultAddress();

        return [
            'firstname' => (string) $people->firstname,
            'lastname' => (string) $people->lastname,
            'email' => Str::bareEmail((string) self::slot($people, ContactTypeEnum::EMAIL)?->value),
            'phone' => (string) self::slot($people, ContactTypeEnum::PHONE)?->value,
            'mobilephone' => (string) self::slot($people, ContactTypeEnum::CELLPHONE)?->value,
            'address' => (string) $address?->address,
            'city' => (string) $address?->city,
            'state' => (string) $address?->state,
            'zip' => (string) $address?->zip,
        ];
    }

    public static function slot(People $people, ContactTypeEnum $type): ?Contact
    {
        /** @var Contact|null $contact */
        $contact = $people->contacts()
            ->where('contacts_types_id', $type->value)
            ->orderBy('id')
            ->first();

        return $contact;
    }

    /**
     * Whether two values of a property are the same contact detail: phones by their digits, emails
     * case-insensitively, so HubSpot's formatting of a number never reads as a change.
     */
    public static function same(string $name, string $a, string $b): bool
    {
        $type = self::CONTACT_TYPES[$name] ?? null;

        if ($type === null) {
            return trim($a) === trim($b);
        }

        return Contact::normalizeValue($a, $type->value) === Contact::normalizeValue($b, $type->value);
    }
}
