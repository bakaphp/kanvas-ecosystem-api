<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Listeners;

use Kanvas\Connectors\SalesAssist\Actions\CreateAIAssistChannelAction;
use Kanvas\Guild\Customers\Services\PeopleAiAssistChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Social\Channels\Events\ChannelMessageAttachedEvent;
use Throwable;

/**
 * Whatever is written on a lead's AI Assist channel, by the team or by the assistant, is on the
 * person's AI Assist channel too: the person is the main record and outlives the lead.
 *
 * Not queued: the copy has to be there when the writer reads the person's channel back.
 */
class MirrorLeadAiAssistMessageToPersonListener
{
    public function handle(ChannelMessageAttachedEvent $event): void
    {
        $channel = $event->channel;

        if (! $channel->isAiAssistChannel() || $channel->entity_namespace !== Lead::class) {
            return;
        }

        // Runs inside Channel::addMessage(), so it must never fail the write on the lead's channel.
        try {
            $people = Lead::query()->notDeleted()->find((int) $channel->entity_id)?->people;

            if ($people === null) {
                return;
            }

            $service = new PeopleAiAssistChannelService();
            $personChannel = $service->find($people);

            if ($personChannel !== null) {
                $service->mirror($event->message, $personChannel);
                // A lead that came to this person from another one (a merge, a corrected owner)
                // brings what it already held.
                $service->copyLeadsHistory($people, $personChannel);

                return;
            }

            // A lead whose channel is older than the person's: opening the person's brings over
            // everything the lead's holds, this message included. It is opened with the assistant
            // that answers on the lead's, and a channel nobody answers on yet opens none.
            $agentId = Session::query()->answeringOn($channel)->value('agents_id');

            if ($agentId === null) {
                return;
            }

            CreateAIAssistChannelAction::ifEnabled(
                $people,
                $channel->app,
                ['ai_assist_agent_id' => (int) $agentId],
                (int) $agentId
            )?->execute();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
