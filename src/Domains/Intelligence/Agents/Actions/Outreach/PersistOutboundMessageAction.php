<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Outreach;

use Baka\Support\Str;
use Kanvas\Communication\Messages\Actions\FindOrCreateConversationChannelAction;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Connectors\Twilio\Enums\MessageTypeEnum as TwilioMessageTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Enums\ChannelCategoryEnum;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;

/**
 * Persist a message already delivered (by an agent tool or a campaign) on the matching protocol channel.
 *
 * Delivery happens first. This action records that exact outbound on the SMS/email channel of the
 * Lead or, for a person with no lead, of the People record, so the activity timeline and future agent
 * turns see one continuous protocol history. It creates no Session.
 *
 * Message CREATED fires last, once the entity links and the delivery SID are on the row, so a Message
 * rule (a CRM note push, a stakeholder notice) sees a tool send the way it sees a reach-out or a channel
 * reply. Nothing on that event delivers: the activities that send to a customer are typed on Channel, so
 * the provider is never called twice.
 */
class PersistOutboundMessageAction
{
    public function __construct(
        private readonly Lead|People $entity,
        private readonly Users $user,
        private readonly string $channelType,
        private readonly string $recipient,
        private readonly string $content,
        private readonly ?string $subject = null,
        private readonly ?Agent $agent = null,
        private readonly bool $fromAi = true,
        private readonly string $tag = 'agent-tool-delivery',
    ) {
    }

    /**
     * @param array<string, mixed> $providerResponse
     *
     * @return array{message: Message, channel: Channel}
     */
    public function execute(array $providerResponse): array
    {
        $people = $this->entity instanceof Lead ? $this->entity->people : $this->entity;
        // A send that names its conversation is filed there, where the customer's answer arrives and
        // whoever owns it (the person, for a lead too). Found by slug alone: a lead-owned twin of
        // the person's conversation would split one thread in two.
        $conversationSlug = Str::trimToNull($providerResponse['channel_slug'] ?? null);
        $channel = $conversationSlug !== null
            ? new FindOrCreateConversationChannelAction(
                $this->entity->app,
                $this->entity->company,
                $conversationSlug
            )->forOutbound(
                $this->recipient,
                $this->user,
                $people?->getId(),
                $this->entity instanceof Lead ? $this->entity : null
            )
            : $this->resolveProtocolChannel();
        $messageType = MessageTypeService::getOrCreate(
            $this->entity->app,
            match ($this->channelType) {
                ChannelCategoryEnum::SMS->value => TwilioMessageTypeEnum::SMS->value,
                ChannelCategoryEnum::EMAIL->value => ChannelCategoryEnum::MAILGUN->value,
                default => 'text',
            },
        );

        $createMessage = new CreateMessageAction(new MessageInput(
            app: $this->entity->app,
            company: $this->entity->company,
            user: $this->user,
            type: $messageType,
            message: AiChatMessagePayload::from([
                'content' => $this->content,
                'from_me' => true,
                'from_ia' => $this->fromAi,
                'agent_id' => $this->agent?->getId(),
                'raw_data' => $providerResponse,
                'message_id' => '--',
                'chat_jid' => $this->recipient,
            ])->toArray(),
            tags: [$this->recipient, $this->tag],
            is_public: 1,
            people: $people,
        ));
        // Not here: the create transaction would fire CREATED before the lead and the SID are on the row.
        $createMessage->runWorkflow = false;
        $message = $createMessage->execute();

        $message->set('communicationChannel', $this->channelType);
        if ($this->subject !== null && $this->subject !== '') {
            $message->set('title', $this->subject);
        }

        $channel->addMessage($message);

        // Also links the message to the lead and the person, each once.
        if ($this->entity instanceof Lead) {
            new LeadChannelService()->recordOnLeadAndPerson($message, $this->entity, $this->user);
        } else {
            new PeopleChannelService()->recordOnPerson($message, $this->entity, $this->user);
        }

        new LinkDeliveryMessageAction($message)->execute($providerResponse);

        $message->fireWorkflow(
            WorkflowEnum::CREATED->value,
            true,
            ['app' => $this->entity->app],
        );

        return ['message' => $message, 'channel' => $channel];
    }

    private function resolveProtocolChannel(): Channel
    {
        $name = $this->entity instanceof Lead
            ? ucfirst($this->channelType) . ' ' . $this->entity->getId()
            : ucfirst($this->channelType) . ' People ' . $this->entity->getId();

        return new CreateChannelAction(ChannelDto::from([
            'apps' => $this->entity->app,
            'companies' => $this->entity->company,
            'users' => $this->entity->user,
            'entity_id' => $this->entity->getId(),
            'entity_namespace' => $this->entity::class,
            'name' => $name,
            'slug' => SessionChannelService::createChannelSlug($this->channelType, $this->recipient),
        ]))->execute();
    }
}
