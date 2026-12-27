<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Services;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;

/**
 * Whose opt-out change is the newer one. Elead gives no date for its "do not text" and "do not email"
 * marks, so a change there is a mark that differs from the last one we read.
 *
 * `$emails` and `$phones` are the lists of an Elead customer, or of the payload we send it.
 */
final class ConsentSyncService
{
    /** @var array<int|string, bool> by normalized address */
    private readonly array $lastSeen;

    public function __construct(
        private readonly ?People $people,
    ) {
        $this->lastSeen = (array) ($people?->get(CustomFieldEnum::CONSENT_LAST_SEEN->value) ?? []);
    }

    public static function forCustomer(string $customerId, Companies $company): self
    {
        /** @var People|null $people */
        $people = People::getByCustomFieldTransactionSafe(
            CustomFieldEnum::CUSTOMER_ID->value,
            $customerId,
            $company
        );

        return new self($people);
    }

    /**
     * Null, not 0, when Elead changed nothing: a 0 would reopen an address the customer stopped here.
     */
    public function optOutToPull(string $address, bool $isEmail, ?bool $closedThere): ?int
    {
        return match (true) {
            $closedThere === null => null,
            $closedThere => $this->reopenedHere($address, $isEmail) ? null : 1,
            default => $this->reopenedThere($address, $isEmail) ? 0 : null,
        };
    }

    /**
     * The payload with the marks Elead should end up with. A change made there is applied here first,
     * because the payload always carries a mark and would undo it.
     */
    public function settle(array $payload, array $emails, array $phones): array
    {
        $marksThere = $this->marks($emails, $phones);

        foreach ($payload['emails'] as $key => $email) {
            if (isset($email['doNotEmail'])) {
                $payload['emails'][$key]['doNotEmail'] = $this->settleAddress($email['address'], true, $marksThere);
            }
        }

        foreach ($payload['phones'] as $key => $phone) {
            if (isset($phone['doNotText'])) {
                $payload['phones'][$key]['doNotText'] = $this->settleAddress($phone['number'], false, $marksThere);
            }
        }

        return $payload;
    }

    public function seen(array $emails, array $phones): array
    {
        return $this->marks($emails, $phones) + $this->lastSeen;
    }

    /**
     * Only the marks Elead holds exactly as we pushed them. Anything else changed there meanwhile, or was
     * not taken, and the next sync has to see it.
     */
    public function confirmed(array $payload, array $emails, array $phones): array
    {
        return array_intersect_assoc(
            $this->marks($payload['emails'], $payload['phones']),
            $this->marks($emails, $phones)
        ) + $this->lastSeen;
    }

    public function holds(array $payload, array $emails, array $phones): bool
    {
        return array_diff_assoc(
            $this->marks($payload['emails'], $payload['phones']),
            $this->marks($emails, $phones)
        ) === [];
    }

    private function settleAddress(string $address, bool $isEmail, array $marksThere): bool
    {
        $closedHere = ConsentGuard::isDestinationOptedOut($this->people, $address, $isEmail);
        $closedThere = $marksThere[self::key($address, $isEmail)] ?? null;

        if ($closedThere === null || $closedThere === $closedHere) {
            return $closedHere;
        }

        if ($closedThere && ! $this->reopenedHere($address, $isEmail)) {
            $this->people
                ->contactsMatching($address, self::types($isEmail))
                ->each(fn (Contact $contact): bool => $contact->opOut());

            return true;
        }

        if (! $closedThere && $this->reopenedThere($address, $isEmail)) {
            $this->people->optInAddress($address, self::types($isEmail));

            return false;
        }

        return $closedHere;
    }

    private function reopenedThere(string $address, bool $isEmail): bool
    {
        return $this->wasClosedThere($address, $isEmail)
            && ! ConsentGuard::isDoNotContact($this->people);
    }

    private function reopenedHere(string $address, bool $isEmail): bool
    {
        return $this->people !== null
            && $this->wasClosedThere($address, $isEmail)
            && $this->people->contactsMatching($address, self::types($isEmail))->isNotEmpty()
            && ! ConsentGuard::isDestinationOptedOut($this->people, $address, $isEmail)
            && ! ConsentGuard::isDoNotContact($this->people);
    }

    private function wasClosedThere(string $address, bool $isEmail): bool
    {
        return (bool) ($this->lastSeen[self::key($address, $isEmail)] ?? false);
    }

    /**
     * One address can be listed twice: a single mark among them closes it.
     *
     * @return array<int|string, bool>
     */
    private function marks(array $emails, array $phones): array
    {
        $marks = [];

        foreach ($emails as $email) {
            if (isset($email['address'], $email['doNotEmail'])) {
                $key = self::key($email['address'], true);
                $marks[$key] = ($marks[$key] ?? false) || $email['doNotEmail'];
            }
        }

        foreach ($phones as $phone) {
            if (isset($phone['number'], $phone['doNotText'])) {
                $key = self::key($phone['number'], false);
                $marks[$key] = ($marks[$key] ?? false) || $phone['doNotText'];
            }
        }

        return $marks;
    }

    private static function key(string $address, bool $isEmail): string
    {
        return Contact::normalizeValue($address, self::types($isEmail)[0]);
    }

    private static function types(bool $isEmail): array
    {
        return $isEmail ? Contact::EMAIL_TYPES : Contact::PHONE_TYPES;
    }
}
