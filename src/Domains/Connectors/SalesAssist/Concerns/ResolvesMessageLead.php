<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Concerns;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;

/**
 * For the activities that copy a message into a dealer CRM, where a note can only be filed on a lead.
 */
trait ResolvesMessageLead
{
    /**
     * The lead the message is linked to. A note a rep types on a person names no lead, so it goes to
     * the lead that person has: the one being worked, else the most recent.
     *
     * Only what sits on the person's Notes channel gets that second chance. Whatever the backend
     * files on their default channel (AI changes, opt-outs, classification) is linked to the person
     * as well, and must not start reaching the CRM because the person happens to have a lead.
     *
     * `$activeLeadOnly` is for a CRM whose note push can change the lead it lands on: there a note
     * on the person never falls back to a lead that is no longer being worked.
     */
    protected function resolveMessageLead(Message $message, bool $activeLeadOnly = false): ?Lead
    {
        $lead = $message->entity(Lead::class);

        if ($lead instanceof Lead) {
            return $lead;
        }

        $notes = $message->channels->first(
            fn (Channel $channel): bool => $channel->isNoteChannel() && $channel->entity_namespace === People::class
        );

        if ($notes === null) {
            return null;
        }

        /** @var People|null $people */
        $people = People::query()
            ->fromApp($message->app)
            ->fromCompany($message->company)
            ->notDeleted()
            ->find($notes->entity_id);

        if ($people === null) {
            return null;
        }

        return $activeLeadOnly
            ? LeadsRepository::getPeopleActiveLead($people)
            : LeadsRepository::getPeopleCurrentLead($people);
    }
}
