<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Listeners;

use Kanvas\Connectors\SalesAssist\Actions\CreateAIAssistChannelAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Events\ChannelMessageAttachedEvent;
use Kanvas\Social\Channels\Models\Channel;

/**
 * Whatever is written on a lead's AI Assist channel, by the team or by the assistant, is copied to
 * the person's AI Assist channel: the person is the main record and outlives the lead.
 *
 * The lead's channel has no listener of its own: a workflow rule on the channel answers there, and
 * the same rule answers on the person's. This only makes the copy.
 *
 * Not queued: the copy has to be there when the writer reads the person's channel back.
 */
class CopyLeadAiAssistMessageToPersonListener
{
    public function handle(ChannelMessageAttachedEvent $event): void
    {
        $leadChannel = $event->channel;

        if (! $leadChannel->isAiAssistChannel() || $leadChannel->entity_namespace !== Lead::class) {
            return;
        }

        // Runs inside Channel::addMessage(), so it must never fail the write on the lead's channel.
        rescue(function () use ($event, $leadChannel): void {
            $people = Lead::query()->notDeleted()->find((int) $leadChannel->entity_id)?->people;

            if ($people === null) {
                return;
            }

            $service = new PeopleAiAssistChannelService();
            $personChannel = $service->findForPeople($people);

            $personChannel !== null
                ? $service->copyMessage($event->message, $personChannel)
                : $this->openPersonChannel($people, $leadChannel);
        });
    }

    /**
     * A lead whose channel is older than the person's. Opening the person's copies everything their
     * leads' channels hold, this message included. It gets the assistant that answers on the lead's,
     * and a lead's channel nobody answers on opens none.
     */
    private function openPersonChannel(People $people, Channel $leadChannel): void
    {
        $agentId = Session::query()->answeringOn($leadChannel)->value('agents_id');

        if ($agentId === null) {
            return;
        }

        CreateAIAssistChannelAction::ifEnabled(
            $people,
            $leadChannel->app,
            ['ai_assist_agent_id' => (int) $agentId],
            (int) $agentId
        )?->execute();
    }
}
