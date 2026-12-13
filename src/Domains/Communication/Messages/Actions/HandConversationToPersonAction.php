<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * A conversation is found by its slug alone, so the one a person's earlier lead opened is where a
 * message about a later lead is filed, and the earlier lead lists it (Lead::socialChannels()).
 * ReceiveMessageAction hands it to the person when they write in; this covers one who never did.
 */
final class HandConversationToPersonAction
{
    public function __construct(
        private readonly Channel $conversation,
        private readonly int $peopleId
    ) {
    }

    public function execute(?Lead $sentFor): Channel
    {
        if (! $this->isAnotherLeads($sentFor)) {
            return $this->conversation;
        }

        $this->conversation->entity_namespace = People::class;
        $this->conversation->entity_id = $this->peopleId;
        $this->conversation->saveOrFail();

        return $this->conversation;
    }

    private function isAnotherLeads(?Lead $sentFor): bool
    {
        $isALeads = in_array(
            $this->conversation->entity_namespace,
            [Lead::class, SystemModules::getLegacyNamespace(Lead::class)],
            true
        );

        return $isALeads
            && (int) $this->conversation->entity_id !== (int) $sentFor?->getId()
            && $this->ownerIsThisPersonsLead();
    }

    /**
     * Two people can share an address (a family phone): a conversation another person's lead owns
     * keeps its owner, or that person's history would move onto this one.
     */
    private function ownerIsThisPersonsLead(): bool
    {
        $ownerPeopleId = Lead::query()
            ->whereKey($this->conversation->entity_id)
            ->where('companies_id', $this->conversation->companies_id)
            ->value('people_id');

        return $ownerPeopleId !== null && (int) $ownerPeopleId === $this->peopleId;
    }
}
