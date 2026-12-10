<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions\Communication;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Actions\FindOrCreateConversationChannelAction;
use Kanvas\Communication\Messages\DataTransferObject\ConversationRef;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Support\TransportManager;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\DataTransferObject\MessageRecipient;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;

/**
 * A message someone on the team writes to a person, naming the medium and which of the person's
 * contacts it goes to. It is posted in the person's conversation on that medium with that address
 * (the channel the customer's answer arrives on), filed on the person's whole history and, when
 * they have a lead, on the lead's, and carries its destination (MessageRecipient). The person is
 * who is written to: one with no lead at all is written to just the same, with nothing of a lead's
 * filed. Nothing is sent here: posting it in the conversation is what the rule that delivers a
 * person's reply hears, and that rule reads the destination off the message whatever vendor
 * carries the medium.
 */
final class CreatePeopleConversationMessageAction
{
    public function __construct(
        private readonly People $people,
        private readonly Apps $app,
        private readonly Users $user
    ) {
    }

    /**
     * @param Lead|null $lead the lead the message is about; without one, the lead the person has,
     *                        when they have any
     */
    public function execute(
        ChannelTypeEnum $channel,
        int $contactId,
        string $text,
        ?Lead $lead = null,
        ?string $subject = null
    ): Message {
        $text = Str::trimToNull($text) ?? throw new ValidationException('The message is empty');
        $recipient = MessageRecipient::for($this->people, $channel, $contactId);
        $lead = $this->leadFor($lead);
        $company = $this->people->company;
        $this->guardCanBeSent($recipient, $lead);
        $conversation = $this->conversationWith($recipient);

        $payload = new AiChatMessagePayload(content: $text, from_me: true, from_ia: false)->toArray();
        $payload['from_human'] = true;
        $payload[MessageRecipient::KEY] = $recipient->toArray();

        $subject = Str::trimToNull($subject);

        if ($subject !== null) {
            $payload['subject'] = $subject;
        }

        $create = new CreateMessageAction(new MessageInput(
            app: $this->app,
            company: $company,
            user: $this->user,
            type: MessageTypeService::getOrCreate($this->app, $conversation->messageVerb),
            message: $payload,
            people: $this->people,
        ));
        // Not here: the create transaction would fire CREATED before the lead and the person are on the row.
        $create->runWorkflow = false;
        $message = $create->execute();

        // The person first, as an inbound message is filed: an unqualified entity() reads the first link.
        $message->addEntity($this->people);
        $this->recordOnHistories($message, $lead);

        // Posted: this is the event the delivery rule runs on.
        new FindOrCreateConversationChannelAction($this->app, $company, $conversation->channelSlug)
            ->forOutbound(
                $conversation->thread,
                $this->user,
                (int) $this->people->getId(),
                $lead
            )
            ->addMessage($message, $this->user);

        $message->fireWorkflow(WorkflowEnum::CREATED->value, true, ['app' => $this->app]);

        return $message;
    }

    /**
     * The rule would refuse these after the fact, with the writer already looking at a message that
     * reads as sent.
     */
    private function guardCanBeSent(MessageRecipient $recipient, ?Lead $lead): void
    {
        $isEmail = $recipient->channel === ChannelTypeEnum::EMAIL;

        // With no lead in hand the question is the one the send asks, so both answer alike.
        $doNotContact = $lead !== null
            ? ConsentGuard::isDoNotContact($this->people, $lead)
            : ConsentGuard::isPersonDoNotContact($this->people);

        if ($doNotContact
            || ConsentGuard::isDestinationOptedOut($this->people, $recipient->address(), $isEmail)
        ) {
            throw new ValidationException('The person asked not to be contacted on ' . $recipient->address());
        }
    }

    /**
     * Attached, not posted: the lead's history and the person's deliver nothing. A person with no
     * lead has only their own history to be on.
     */
    private function recordOnHistories(Message $message, ?Lead $lead): void
    {
        if ($lead === null) {
            new PeopleChannelService()->recordOnPerson($message, $this->people, $this->user);

            return;
        }

        $message->addEntity($lead);
        new LeadChannelService()->recordOnLeadAndPerson($message, $lead, $this->user);
    }

    /**
     * The person's conversation on that medium with that address, as the provider the company
     * sends through names it.
     */
    private function conversationWith(MessageRecipient $recipient): ConversationRef
    {
        $connection = Communication::for($this->app, $this->people->company)
            ->connectionFor($recipient->channel);

        // One that is switched off still exists: the rule would refuse the message after it was filed.
        if ($connection === null || $connection->unavailableReason() !== null) {
            throw new ValidationException(
                'The company has no ' . $recipient->channel->value . ' connection to send from'
            );
        }

        return new TransportManager()
            ->for($connection->provider, $recipient->channel)
            ->conversation($connection, $recipient->address());
    }

    /**
     * A lead the caller names must be this person's. Without one it is the lead being worked, else
     * their latest, the same one a send through Communication is filed on. Null when the person has
     * none: the message is theirs, a lead is not needed to write to them.
     */
    private function leadFor(?Lead $lead): ?Lead
    {
        if ($lead !== null && (int) $lead->people_id !== (int) $this->people->getId()) {
            throw new ValidationException('The lead does not belong to this person');
        }

        return $lead ?? LeadsRepository::getPeopleCurrentLead($this->people);
    }
}
