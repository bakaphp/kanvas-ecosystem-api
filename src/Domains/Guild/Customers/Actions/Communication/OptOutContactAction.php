<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions\Communication;

use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Concerns\RecordsOptOutNotes;
use Kanvas\Guild\Customers\DataTransferObject\ConsentOutcome;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ConsentMatchEnum;
use Kanvas\Guild\Customers\Enums\ConsentSignalEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * Opts out one address and nothing else: the person's other contacts, their leads and their AI
 * settings stay as they were. ConsentGuard::isDestinationOptedOut() is what then refuses a send to it.
 *
 * No COMPLIANCE_INTERNAL handoff here: it opts out every phone the person has and ends follow-up.
 */
final class OptOutContactAction
{
    use RecordsOptOutNotes;

    /**
     * @param Collection<int, Contact> $contacts the rows holding the address (People::contactsMatching())
     */
    public function __construct(
        private readonly People $people,
        private readonly Collection $contacts,
        private readonly string $sourceChannel,
        private readonly ?Lead $lead = null,
        private readonly ?string $reason = null,
        private readonly ConsentMatchEnum $match = ConsentMatchEnum::EXACT,
    ) {
    }

    public function execute(): ConsentOutcome
    {
        $optedOut = $this->contacts
            ->reject(fn (Contact $contact): bool => $contact->isOptedOut())
            ->each(fn (Contact $contact): bool => $contact->opOut());

        // Someone already do-not-contact as a whole was acknowledged then; a second one is not allowed.
        $alreadyOptedOut = $optedOut->isEmpty()
            || (bool) $this->people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value);

        if ($optedOut->isNotEmpty()) {
            $this->recordOptOutNotes($this->noteBody((string) $optedOut->first()->value));
        }

        return new ConsentOutcome(
            signal: ConsentSignalEnum::STOP,
            applied: ! $alreadyOptedOut,
            alreadyOptedOut: $alreadyOptedOut,
            contactsOptedOut: $optedOut->count(),
            match: $this->match,
        );
    }

    private function noteBody(string $address): string
    {
        $reason = $this->storedReason();

        return sprintf(
            'Opt-out honored from %s%s for %s only. Their other contacts are unchanged.%s',
            $this->sourceChannel,
            $reason !== null ? sprintf(' — "%s"', $reason) : '',
            $address,
            $this->match->reviewNote() ?? '',
        );
    }
}
