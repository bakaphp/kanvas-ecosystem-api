<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * A provider took a message for a person and the message is in its conversation: that conversation
 * is where they were last written to, for the person and for the lead the send is about.
 *
 * Called from the two places a delivery meets its message, whoever filed it: the ledger filing its
 * own (DispatchDeliveryAction) and a caller linking the one it filed (LinkDeliveryMessageAction).
 * So the channel remembered is the one the message is really in, else the delivery's own when it
 * already exists, and none is opened for it.
 */
final class RememberConversationUsedAction
{
    public function __construct(
        private readonly Delivery $delivery,
    ) {
    }

    /**
     * @param Channel|null $filedOn the conversation, when the caller just filed the message on it
     */
    public function execute(Message $message, ?Channel $filedOn = null): void
    {
        // The message is out: what is remembered about it never tells the caller it was not.
        try {
            $this->remember($message, $filedOn);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function remember(Message $message, ?Channel $filedOn): void
    {
        $request = $this->delivery->request;
        $people = $request->people;

        // Only a send that left, and never the acknowledgement of a stop request: that one is the
        // system's word, not a conversation of ours.
        if (
            $people === null
            || $this->delivery->accepted_at === null
            || $request->tag === Communication::OPT_OUT_CONFIRMATION
        ) {
            return;
        }

        $channel = $filedOn
            ?? ChannelPreferenceService::conversationOf($message)
            ?? $this->conversationOfDelivery();

        if ($channel === null) {
            return;
        }

        // The lead the send names, else the one its message is filed on; the service falls back
        // to the person's active lead.
        $about = $request->lead ?? $message->entity(Lead::class);

        new ChannelPreferenceService($people, $about instanceof Lead ? $about : null)
            ->rememberChannelUsed($channel);
    }

    /**
     * A reach-out files its message on the person's and the lead's history alone, so the message is
     * in no conversation: the one the delivery belongs to stands in, when it is already there.
     * Never opened here: an empty conversation would be offered as a place to write from.
     */
    private function conversationOfDelivery(): ?Channel
    {
        return Channel::query()
            ->fromApp($this->delivery->app)
            ->fromCompany($this->delivery->company->getId())
            ->where('slug', $this->delivery->conversation()->channelSlug)
            ->notDeleted()
            ->orderByDesc('last_message_id')
            ->first();
    }
}
