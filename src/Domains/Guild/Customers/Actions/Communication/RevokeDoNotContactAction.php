<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions\Communication;

use Kanvas\Guild\Customers\DataTransferObject\ConsentOutcome;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ConsentSignalEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * START / UNSTOP — the inverse of OptOutContactAction, and of ApplyDoNotContactAction, where it is
 * deliberately not symmetric.
 *
 * Opting back in re-enables only the address the request came from. A blanket opt-in would also
 * clear opt-outs this person never revoked here — a hard bounce, or a `doNotEmail` pushed in by a
 * DMS sync — and re-open channels they never asked to re-open. Wide to silence, narrow to resume.
 */
final class RevokeDoNotContactAction
{
    public function __construct(
        private readonly People $people,
        private readonly string $sourceChannel,
        private readonly ?Lead $lead = null,
        private readonly ?string $contactValue = null,
    ) {
    }

    public function execute(): ConsentOutcome
    {
        if (! (bool) $this->people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value)) {
            return $this->optInAddressOnly();
        }

        [$contactsOptedIn, $leadsCleared] = $this->clear();

        return new ConsentOutcome(
            signal: ConsentSignalEnum::START,
            applied: true,
            contactsOptedOut: $contactsOptedIn,
            leadsFlagged: $leadsCleared,
        );
    }

    /**
     * Not transactional, for the same reason as ApplyDoNotContactAction: the flags are custom
     * fields on `ecosystem` and the contact rows are on `crm`, so one transaction cannot span them.
     *
     * Ordered the opposite way round, though. Here the person-level flag is cleared LAST, so a
     * failure part way through leaves the person still silenced rather than half re-subscribed —
     * for a revocation the safe direction to fail is "stays opted out".
     *
     * @return array{0: int, 1: int} contacts opted back in, leads cleared
     */
    private function clear(): array
    {
        $contactsOptedIn = $this->optInSourceContact();

        $leadsCleared = 0;

        foreach ($this->people->leads()->fromApp($this->people->app)->get() as $lead) {
            if (! (bool) $lead->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value)) {
                continue;
            }

            $lead->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 0);

            // Drop the manual pin rather than guessing a mode: resolveAiMode then falls back to the
            // lead-type / company default, which is where the lead was before it was silenced.
            $lead->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, false);

            // The acknowledgement allowance is per revocation, not per lifetime — a stamp left
            // standing silences the acknowledgement for every later stop request on this lead.
            // Deleted, not set to null: the gate reads `get(...) !== null`, and a stored null passes.
            $lead->del(ConsentConfigurationEnum::CONFIRMATION_SENT_AT->value);

            $leadsCleared++;
        }

        $this->people->set(ConsentConfigurationEnum::DO_NOT_CONTACT->value, 0);
        // The person carries the pin their lead was silenced with (ApplyAiModeAction).
        $this->people->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, false);

        return [$contactsOptedIn, $leadsCleared];
    }

    /**
     * The undo of OptOutContactAction, which flags no person and no lead.
     */
    private function optInAddressOnly(): ConsentOutcome
    {
        $contactsOptedIn = $this->optInSourceContact();

        if ($contactsOptedIn > 0) {
            foreach ($this->people->leads()->fromApp($this->people->app)->get() as $lead) {
                $lead->del(ConsentConfigurationEnum::CONFIRMATION_SENT_AT->value);
            }
        }

        return new ConsentOutcome(
            signal: ConsentSignalEnum::START,
            applied: $contactsOptedIn > 0,
            contactsOptedOut: $contactsOptedIn,
        );
    }

    private function optInSourceContact(): int
    {
        return $this->people
            ->contactsMatching((string) $this->contactValue, Contact::typesForChannel($this->sourceChannel))
            ->filter(fn (Contact $contact): bool => $contact->isOptedOut())
            ->each(fn (Contact $contact): bool => $contact->optIn())
            ->count();
    }
}
