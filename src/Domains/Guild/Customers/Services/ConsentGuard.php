<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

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
}
