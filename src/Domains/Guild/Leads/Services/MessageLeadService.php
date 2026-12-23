<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;

/**
 * Which lead a message is about, for whatever has to file it on one (a CRM keeps notes on leads only).
 */
class MessageLeadService
{
    public function __construct(
        protected Message $message
    ) {
    }

    /**
     * The lead the message is linked to. A note a rep types on a person names no lead, so it goes to
     * the lead that person has: the one being worked, else the most recent.
     *
     * Only what sits on the person's Notes channel gets that second chance. Whatever the backend
     * files on their default channel (AI changes, opt-outs, classification) is linked to the person
     * as well, and must not start reaching a CRM because the person happens to have a lead.
     *
     * `$activeLeadOnly` is for a caller that can change the lead it lands on: there a note on the
     * person never falls back to a lead that is no longer being worked.
     */
    public function lead(bool $activeLeadOnly = false): ?Lead
    {
        $lead = $this->message->entity(Lead::class);

        if ($lead instanceof Lead) {
            return $lead;
        }

        $notes = $this->personNotesChannel();

        if ($notes === null) {
            return null;
        }

        /** @var People|null $people */
        $people = People::query()
            ->fromApp($this->message->app)
            ->fromCompany($this->message->company)
            ->notDeleted()
            ->find($notes->entity_id);

        if ($people === null) {
            return null;
        }

        return $activeLeadOnly
            ? LeadsRepository::getPeopleActiveLead($people)
            : LeadsRepository::getPeopleCurrentLead($people);
    }

    /**
     * The person's Notes channel a rep typed this message on. Null for an agent's answer to a rep there:
     * its rules are fired before it joins the channel, so whether it was found would depend on timing.
     */
    public function personNotesChannel(): ?Channel
    {
        if ($this->message->getMessage()['from_ia'] ?? false) {
            return null;
        }

        return $this->message->channels->first(
            fn (Channel $channel): bool => $channel->isNoteChannel() && $channel->entity_namespace === People::class
        );
    }
}
