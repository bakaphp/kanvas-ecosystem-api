<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * Per-deal conversation channel keyed by Lead. Sits alongside the People
 * channel — same messages, two channels: People for durable cross-lead
 * history, Lead for deal-scoped UI surfaces (CRM dashboard).
 */
class LeadChannelService
{
    private const SLUG_PREFIX = 'lead-channel-';

    /**
     * The channel a lead is given when it is created, the one its page reads reports and files from.
     * Its slug is the lead's uuid. Contact channels belong to the same lead and can be older, so
     * "the lead's first channel" is not a way to find it.
     */
    public function findOrCreateDefaultChannel(Lead $lead): Channel
    {
        $dto = new ChannelDto(
            apps: $lead->app,
            companies: $lead->company,
            users: $this->resolveOwnerUser($lead, $lead->company, $lead->user),
            entity_id: (string) $lead->getKey(),
            entity_namespace: Lead::class,
            name: ChannelNameEnum::DEFAULT->value,
            description: ! empty($lead->description) ? $lead->description : (string) $lead->uuid,
            slug: (string) $lead->uuid,
        );

        return new CreateChannelAction($dto)->execute();
    }

    /**
     * The one way a report on a lead (an engagement, an ID check, an OFAC screening, a credit score)
     * reaches the lead's page.
     */
    public function addToDefaultChannel(Message $message, Lead $lead, ?Users $user = null): Channel
    {
        $channel = $this->findOrCreateDefaultChannel($lead);
        $channel->addMessage($message, $user);

        return $channel;
    }

    public function findOrCreateForLead(
        Lead $lead,
        Apps $app,
        Companies $company,
        ?Users $user = null,
    ): Channel {
        $owner = $this->resolveOwnerUser($lead, $company, $user);

        $dto = new ChannelDto(
            apps: $app,
            companies: $company,
            users: $owner,
            entity_id: $lead->getId(),
            entity_namespace: Lead::class,
            name: 'Conversation - ' . trim((string) $lead->title),
            description: 'Deal-scoped conversation channel.',
            slug: $this->slugFor($lead),
        );

        return new CreateChannelAction($dto)->execute();
    }

    /**
     * @return Channel|null the lead's channel when the message was not on it yet
     */
    public function attachMessageToLeadChannel(
        Message $message,
        Lead $lead,
        Apps $app,
        Companies $company,
        ?Users $user = null,
    ): ?Channel {
        $channel = $this->findOrCreateForLead($lead, $app, $company, $user);
        $owner = $this->resolveOwnerUser($lead, $company, $user);

        $alreadyInChannel = $channel->messages()
            ->where('messages.id', $message->getId())
            ->exists();

        if (! $alreadyInChannel) {
            $channel->messages()->attach($message->getId(), [
                'users_id' => $message->users_id ?? $owner->getId(),
                'created_at' => now(),
                'updated_at' => now(),
                'is_deleted' => 0,
            ]);
        }

        $message->addEntity($lead);

        return $alreadyInChannel ? null : $channel;
    }

    /**
     * A message of the lead's customer conversation, on both of its histories: the lead's channel
     * (what happened during this lead) and the person's (the whole conversation, across every lead
     * they ever had). Attached, not posted: nothing is delivered again and no rule runs. Only the
     * lead page is told, when the conversation it was posted on belongs to the person.
     */
    public function recordOnLeadAndPerson(Message $message, Lead $lead, ?Users $user = null): void
    {
        $leadChannel = $this->attachMessageToLeadChannel(
            $message,
            $lead,
            $lead->app,
            $lead->company,
            $user
        );

        if ($leadChannel !== null) {
            $this->announceOnLead($leadChannel, $message, $lead);
        }

        if ($lead->people !== null) {
            new PeopleChannelService()->recordOnPerson($message, $lead->people, $user);
        }
    }

    /**
     * The lead page listens on the lead's Pusher channel only, and a conversation the person owns
     * announces on the person's. One the lead owns already announced it there when it was posted.
     */
    private function announceOnLead(Channel $leadChannel, Message $message, Lead $lead): void
    {
        if (! $message->isBroadcastable()) {
            return;
        }

        $announcedByTheLeadsConversation = $lead->socialChannels()
            ->whereKeyNot($leadChannel->getId())
            ->whereHas('messages', fn (Builder $query) => $query->whereKey($message->getId()))
            ->exists();

        if (! $announcedByTheLeadsConversation) {
            ChannelMessageCreatedEvent::dispatch($leadChannel, $message);
        }
    }

    public function slugFor(Lead $lead): string
    {
        return self::SLUG_PREFIX . $lead->getId();
    }

    /**
     * Caller-supplied user → AI agent user → Lead creator. No auth() —
     * runs in queued/background contexts where no request is in scope.
     */
    private function resolveOwnerUser(Lead $lead, Companies $company, ?Users $user): Users
    {
        if ($user !== null) {
            return $user;
        }

        $aiAgentUser = $company->getAiAgentUser();
        if ($aiAgentUser !== null) {
            return $aiAgentUser;
        }

        $creator = $lead->user;
        if ($creator instanceof Users) {
            return $creator;
        }

        throw new ValidationException(
            'Cannot create or attach to a Lead channel: no user passed in, '
            . 'no AI agent user configured for company ' . $company->getId()
            . ', and Lead row ' . $lead->getId() . ' has no creator.'
        );
    }
}
