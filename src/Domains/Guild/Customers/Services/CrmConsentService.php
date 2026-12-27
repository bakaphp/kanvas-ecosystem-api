<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;

/**
 * Keeps opt-outs in step with a CRM, where the newest change wins. A CRM gives no date for its opt-outs,
 * so a change there is a value that differs from the last one read, kept on the person per address.
 *
 * A connector only says what its CRM holds for an address: closed, open, or null when it does not say.
 */
final class CrmConsentService
{
    /** @var array<int|string, bool> closed or open, by normalized address */
    private readonly array $lastRead;

    /**
     * @param string $customField where this CRM's last read is kept on the person
     */
    public function __construct(
        private readonly ?People $people,
        private readonly string $customField,
    ) {
        $this->lastRead = (array) ($people?->get($customField) ?? []);
    }

    /**
     * One address can be listed twice in a CRM: a single opt-out among them closes it.
     *
     * @param list<array{0: string, 1: bool, 2: ?bool}> $entries address, is an email, closed there
     * @return array<int|string, bool>
     */
    public static function marks(array $entries): array
    {
        $marks = [];

        foreach ($entries as [$address, $isEmail, $closed]) {
            $key = self::key($address, $isEmail);

            if ($closed !== null && $key !== '') {
                $marks[$key] = ($marks[$key] ?? false) || $closed;
            }
        }

        return $marks;
    }

    public static function markFor(array $marks, string $address, bool $isEmail): ?bool
    {
        return $marks[self::key($address, $isEmail)] ?? null;
    }

    /**
     * The `is_opt_out` a pull should carry. Null, not 0, when nothing changed there: a 0 would reopen an
     * address the customer stopped here.
     */
    public function optOutToPull(string $address, bool $isEmail, ?bool $closedThere): ?int
    {
        return match (true) {
            $closedThere === null => null,
            $closedThere => $this->reopenedHere($address, $isEmail) ? null : 1,
            default => $this->reopenedThere($address, $isEmail, $closedThere) ? 0 : null,
        };
    }

    /**
     * Whether the CRM should end up with the address closed. A change made there is applied here first, or
     * the push would undo it.
     */
    public function settleForPush(string $address, bool $isEmail, ?bool $closedThere): bool
    {
        $closedHere = ConsentGuard::isDestinationOptedOut($this->people, $address, $isEmail);

        if ($closedThere === true && ! $closedHere && ! $this->reopenedHere($address, $isEmail)) {
            $this->people
                ?->contactsMatching($address, self::types($isEmail))
                ->each(fn (Contact $contact): bool => $contact->opOut());

            return true;
        }

        if ($closedHere && $this->reopenedThere($address, $isEmail, $closedThere)) {
            $this->people?->optInAddress($address, self::types($isEmail));

            return false;
        }

        return $closedHere;
    }

    public function reopenedThere(string $address, bool $isEmail, ?bool $closedThere): bool
    {
        return $closedThere === false
            && $this->wasClosedThere($address, $isEmail)
            && ! ConsentGuard::isDoNotContact($this->people);
    }

    /**
     * Laid over the last read, because a CRM can answer without its opt-outs.
     */
    public function withLastRead(array $marks): array
    {
        return $marks + $this->lastRead;
    }

    public static function holds(array $pushed, array $stored): bool
    {
        return array_diff_assoc($pushed, $stored) === [];
    }

    /**
     * Only what the CRM holds exactly as pushed. Anything else was not taken or changed there meanwhile, and
     * the next sync has to see it.
     *
     * With $stored null, when it could not be read back, only our opt-ins count as taken: a later STOP would
     * otherwise find our own opt-in there, read it as a rep's and be undone.
     */
    public function remember(array $pushed, ?array $stored): void
    {
        $taken = $stored === null
            ? array_filter($pushed, fn (bool $closed): bool => ! $closed)
            : array_intersect_assoc($pushed, $stored);

        $this->people?->set($this->customField, $this->withLastRead($taken));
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
        return (bool) ($this->lastRead[self::key($address, $isEmail)] ?? false);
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
