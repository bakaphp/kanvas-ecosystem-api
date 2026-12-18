<?php

declare(strict_types=1);

namespace Kanvas\ActionEngine\Engagements\Actions;

use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;

/**
 * An action sent on a lead is also in the conversation of the lead's person and of the person it
 * was sent to, when that is someone else (a co-buyer). The same message, attached: the lead's
 * channel is where it was posted and where its rules ran, and the conversation's last message stays
 * a message from or to the customer.
 */
class AttachLeadActionToPeopleChannelsAction
{
    public function __construct(
        protected readonly Lead $lead,
        protected readonly ?People $sentTo,
        protected readonly Message $message,
    ) {
    }

    /**
     * @return int the conversations the message was not in yet
     */
    public function execute(): int
    {
        $conversations = new PeopleChannelService();
        $attached = 0;

        foreach ($this->people() as $people) {
            // Never fails the action it follows: the message is already on the lead.
            $attached += (int) rescue(
                fn (): bool => $conversations->placeOnPersonChannel(
                    $this->message,
                    $people,
                    Channel::attachedAfterTheOriginal()
                ),
                false
            );
        }

        return $attached;
    }

    /**
     * Only people of the lead's own company: an attach never lands in another company's channel.
     *
     * @return Collection<int, People>
     */
    public function people(): Collection
    {
        return collect([$this->lead->people, $this->sentTo])
            ->filter(
                fn (?People $people): bool => $people !== null
                    && (int) $people->companies_id === (int) $this->lead->companies_id
            )
            ->unique(fn (People $people): int => (int) $people->getId())
            ->values();
    }
}
