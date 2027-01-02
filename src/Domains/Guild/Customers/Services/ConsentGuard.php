<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * The two questions every outbound path has to ask before it speaks. One implementation, so a new
 * way of sending cannot ship with its own, slightly different, idea of who may be contacted.
 */
final class ConsentGuard
{
    /**
     * The people-level flag is not redundant with the lead one. ApplyDoNotContactAction flags every
     * lead that exists at the time, but a connector sync can create a NEW lead for the same person
     * afterwards, and that lead carries no flag of its own.
     */
    public static function isDoNotContact(?People $people, ?Lead $lead = null): bool
    {
        return (bool) $lead?->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value)
            || (bool) $people?->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value);
    }

    /**
     * For a sender with no lead in hand. Opt-outs from before the people-level flag existed were
     * written on the lead only, so every lead of the person still counts.
     */
    public static function isPersonDoNotContact(People $people): bool
    {
        return self::isDoNotContact($people)
            || $people->leads()->get()->contains(
                fn (Lead $lead): bool => (bool) $lead->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value)
            );
    }

    /**
     * Per-address opt-out: a STOP or an unsubscribe from that address, a rep's switch, or a DMS sync
     * pushing `doNotEmail`.
     */
    public static function isDestinationOptedOut(?People $people, string $destination, bool $isEmail): bool
    {
        if ($people === null) {
            return false;
        }

        return $people
            ->contactsMatching($destination, $isEmail ? Contact::EMAIL_TYPES : Contact::PHONE_TYPES)
            ->contains(fn (Contact $contact): bool => $contact->isOptedOut());
    }

    public static function doNotContactEmails(array $emails, Companies $company, AppInterface $app): array
    {
        if ($emails === []) {
            return [];
        }

        $contacts = Contact::query()
            ->join('peoples', 'peoples.id', '=', 'peoples_contacts.peoples_id')
            ->where('peoples.apps_id', $app->getId())
            ->where('peoples.companies_id', $company->getId())
            ->where('peoples.is_deleted', 0)
            ->whereIn('peoples_contacts.contacts_types_id', Contact::EMAIL_TYPES)
            ->whereIn('peoples_contacts.value', $emails)
            ->where('peoples_contacts.is_deleted', 0)
            ->get(['peoples_contacts.peoples_id', 'peoples_contacts.value', 'peoples_contacts.is_opt_out'])
            ->groupBy('peoples_id');

        $people = People::query()->whereIn('id', $contacts->keys()->all())->get()->keyBy('id');
        $blocked = [];

        foreach ($contacts as $peopleId => $personContacts) {
            $optedOut = $personContacts->filter(fn (Contact $contact): bool => $contact->is_opt_out === 1);

            foreach ($optedOut as $contact) {
                $blocked[Str::lowerTrim($contact->value)] = true;
            }

            $person = $people->get($peopleId);

            if ($person === null || ! self::isPersonDoNotContact($person)) {
                continue;
            }

            foreach ($personContacts as $contact) {
                $blocked[Str::lowerTrim($contact->value)] = true;
            }
        }

        return $blocked;
    }
}
