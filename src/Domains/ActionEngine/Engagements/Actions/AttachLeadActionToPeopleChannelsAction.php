<?php

declare(strict_types=1);

namespace Kanvas\ActionEngine\Engagements\Actions;

use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;

/**
 * An action sent on a lead is also on the default channel of the lead's person and of the person it
 * was sent to, when that is someone else (a co-buyer). The same message, attached: the lead's
 * channel is where it was posted and where its rules ran.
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
     * @return int the channels the message was not on yet
     */
    public function execute(bool $announce = true): int
    {
        $attached = 0;

        foreach ($this->people() as $people) {
            // Never fails the action it follows: the message is already on the lead.
            $attached += (int) rescue(
                fn (): bool => $people->findOrCreateDefaultChannel()->attachFromAnotherChannel(
                    $this->message,
                    announce: $announce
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
