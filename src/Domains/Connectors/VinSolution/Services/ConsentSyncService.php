<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Enums\SmsSubscriberStatusEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Guild\Customers\Models\Contact as CustomerContact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;

/**
 * Tells a person's opt-in apart from an old value. VinSolutions gives no date for a status, so an
 * "OptIn" there is a rep's change only when the last thing we read was an "OptOut".
 */
final class ConsentSyncService
{
    private const string DO_NOT_EMAIL = 'DoNotEmail';

    private readonly array $lastSeen;

    public function __construct(
        private readonly ?People $people,
    ) {
        $this->lastSeen = (array) ($people?->get(CustomFieldEnum::CONSENT_LAST_SEEN->value) ?? []);
    }

    public function textsReopenedInCrm(Contact $contact, string $number): bool
    {
        return $this->lastTextStatus($number) === SmsSubscriberStatusEnum::OPTED_OUT->value
            && $contact->textStatus($number) === SmsSubscriberStatusEnum::OPTED_IN->value
            && ! ConsentGuard::isDoNotContact($this->people);
    }

    public function textsReopenedHere(Contact $contact, string $number): bool
    {
        return $this->people !== null
            && $this->lastTextStatus($number) === SmsSubscriberStatusEnum::OPTED_OUT->value
            && $contact->hasOptedOutOfTexts($number)
            && $this->people->contactsMatching($number, CustomerContact::PHONE_TYPES)->isNotEmpty()
            && ! ConsentGuard::isDestinationOptedOut($this->people, $number, false)
            && ! ConsentGuard::isDoNotContact($this->people);
    }

    public function emailReopenedInCrm(Contact $contact): bool
    {
        return ($this->lastSeen[self::DO_NOT_EMAIL] ?? false) === true
            && ($contact->information[self::DO_NOT_EMAIL] ?? null) === false
            && ! ConsentGuard::isDoNotContact($this->people);
    }

    /**
     * Laid over what was stored, because a contact from a VinSolutions search can come without its text
     * preferences. A number reopened under a "do not call" stays closed here, so its opt-out is kept and
     * the reopening still counts once the "do not call" is lifted.
     */
    public function seen(Contact $contact): array
    {
        $texts = array_filter(
            $contact->textStatuses(),
            fn (int|string $number): bool => ! $contact->isDoNotCall()
                || ! $this->textsReopenedInCrm($contact, (string) $number),
            ARRAY_FILTER_USE_KEY
        );

        $email = isset($contact->information[self::DO_NOT_EMAIL])
            ? [self::DO_NOT_EMAIL => (bool) $contact->information[self::DO_NOT_EMAIL]]
            : [];

        return $email + $texts + $this->lastSeen;
    }

    /**
     * Only what VinSolutions holds exactly as we pushed it. Anything else changed there meanwhile, and the
     * next sync has to see that change.
     */
    public function confirmed(Contact $pushed, Contact $stored): array
    {
        return array_intersect_assoc($this->seen($stored), $this->seen($pushed)) + $this->lastSeen;
    }

    private function lastTextStatus(string $number): ?string
    {
        return $this->lastSeen[Contact::normalizePhone($number)] ?? null;
    }
}
