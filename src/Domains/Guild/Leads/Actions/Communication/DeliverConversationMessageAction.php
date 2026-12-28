<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Actions\Communication;

use Baka\Support\Str;
use Illuminate\Support\Collection;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\EmailOptions;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Actions\Communication\SendMessageToPeopleAction;
use Kanvas\Guild\Customers\Actions\FollowPeopleOnMessageAction;
use Kanvas\Guild\Customers\DataTransferObject\MessageRecipient;
use Kanvas\Guild\Customers\Exceptions\NothingToSendException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\FollowLeadOnMessageAction;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Guild\Leads\Support\LeadEmailPlaceholders;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Social\Channels\Events\ChannelMessageUpdatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Enums\ChannelCategoryEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A message someone on our side filed in a customer's conversation (a person on the team, an AI
 * that runs outside Kanvas) goes to the customer on the medium the conversation is in.
 *
 * A person writing takes the lead over (the AI steps back); another AI does not. A message that
 * did not leave is noted on the lead (`failed`) and never counts as an answer; one with nothing to
 * send, or to a recipient who opted out, is neither delivered nor failed.
 *
 * The person is who is written to, the lead is what the send is filed under: a message addressed to
 * one of a person's contacts that links no lead leaves the same way, with nothing of a lead's
 * written. Whose it is is read off the message, never off the channel it was posted on.
 */
final class DeliverConversationMessageAction
{
    public const string NOT_DELIVERED_TAG = 'reply-not-delivered';

    public function __construct(
        private readonly Channel $channel,
        private readonly Message $message,
        private readonly bool $writtenByPerson
    ) {
    }

    /**
     * @param string|null $from a number to text from, used when the company has it as a connection
     *
     * @return array{message: string, result: array<string, mixed>|null, delivered: bool, failed: bool}
     */
    public function execute(?string $from = null, ?string $title = null): array
    {
        // The ledger files a send in its conversation once it has left (a person's send from the
        // inbox is filed as theirs): delivering that filing would reach the customer twice.
        if (isset($this->message->message['communication']['delivery_id'])) {
            return $this->skipped('The message already left through Communication');
        }

        $content = (string) ($this->message->message['content'] ?? '');
        $files = $this->message->getFiles();

        if ($content === '' && $files->isEmpty()) {
            return $this->skipped('Message content and files are both empty');
        }

        $lead = $this->message->preferredEntity(Lead::class);
        // Before the channel is asked whose it is: a conversation is found by its address alone, so
        // the one this message was posted on may be another person's lead's (a shared number).
        $people = $lead instanceof Lead ? null : $this->addressedPersonWithoutLead();

        if ($people !== null) {
            return $this->deliverToPerson(
                $people,
                $content,
                $files,
                $title
            );
        }

        $lead = $lead instanceof Lead ? $lead : $this->channel->entityData();

        if (! $lead instanceof Lead) {
            return $this->skipped('The conversation is not a lead\'s');
        }

        $recipient = $lead->people !== null
            ? MessageRecipient::fromMessage($this->message, $lead->people)
            : null;
        $medium = $recipient?->channel->value ?? $this->medium();

        // Addressed to one of the person's contacts that is no longer theirs: never to another address.
        if ($recipient === null && MessageRecipient::isOn($this->message)) {
            return $this->notDelivered(
                $lead,
                $medium,
                $content,
                'The contact the message was addressed to is no longer on the person'
            );
        }

        // Nothing stamps `communication` on a message this action sends, so a rule run twice on an
        // addressed message would reach the customer twice.
        if ($recipient !== null
            && Delivery::query()->where('message_id', $this->message->getId())->exists()
        ) {
            return $this->skipped('The message was already handed to a provider');
        }

        // A number the caller named is its choice; otherwise the conversation's own number.
        $connection = $from === null ? $this->conversationConnection($medium) : null;

        if ($connection === null
            && ! Communication::for($lead->app, $lead->company)->isReady(ChannelTypeEnum::from($medium))
        ) {
            return $this->notDelivered(
                $lead,
                $medium,
                $content,
                'The company has no ' . $medium . ' connection to send from'
            );
        }

        $this->supersedeHeldDraft();

        if ($this->writtenByPerson) {
            $lead->announceAiTrigger(TriggersEnum::HUMAN_TAKEOVER->value);
            $lead->set(ConfigurationEnum::CONTACTED->value, LeadGroupStatusEnum::CONTACTED->value);
            $lead->setContactStatus(LeadGroupStatusEnum::CONTACTED);
        }

        $body = $this->bodyToSend($medium, $content);

        $sender = new SendMessageToLeadAction($lead)->inConversationOn($connection);

        if ($this->writtenByPerson) {
            // Message::user is a UserFullTableName, not the Users a signature is read from.
            $sender->sentByUser(Users::where('id', $this->message->users_id)->notDeleted()->first());
        }

        try {
            $result = $sender->execute(
                channel: $medium,
                message: $body,
                from: $from,
                title: $title ?? Str::trimToNull($this->message->message['subject'] ?? null),
                signature: false,
                files: $files->isNotEmpty() ? $files : null,
                to: $recipient?->address()
            );
        } catch (Throwable $exception) {
            $this->recordNotDeliveredNote(
                $lead,
                $medium,
                $content,
                $exception->getMessage()
            );

            throw $exception;
        }

        $this->recordSent($content, $result);
        // On the message by now; the result is kept with every run of the rule.
        unset($result['block_items']);

        if (($result['success'] ?? true) === false) {
            // A recipient who unsubscribed with the carrier already left its own note on the lead.
            return ($result['opted_out'] ?? false) === true
                ? $this->skipped('Recipient opted out of ' . $medium, $result)
                : $this->notDelivered(
                    $lead,
                    $medium,
                    $content,
                    (string) ($result['error'] ?? 'the provider refused it'),
                    $result
                );
        }

        // Written on whichever channel the rep had open: once it left, it is part of the lead's
        // history and the person's whole conversation as well.
        new LeadChannelService()->recordOnLeadAndPerson($this->message, $lead, $this->message->user);
        new MarkLeadMessagesAsRespondedAction($lead, $this->message)->execute();
        new NotifyLeadStakeholdersService($lead)->onAgentReply($this->message, isHuman: $this->writtenByPerson);

        if ($this->writtenByPerson && $this->message->user instanceof Users) {
            new FollowLeadOnMessageAction($lead, $this->message->user)->execute();
        }

        return [
            'message' => 'Message sent to lead via ' . $medium,
            'result' => $result,
            'delivered' => true,
            'failed' => false,
        ];
    }

    /**
     * The person a message that links no lead is for: only one that names which of their contacts
     * it goes to (sendMessageToPeopleContact) and is filed on them. Anything else is whose the
     * channel says, as it always was.
     */
    private function addressedPersonWithoutLead(): ?People
    {
        if (! MessageRecipient::isOn($this->message)) {
            return null;
        }

        $people = $this->message->entity(People::class);

        return $people instanceof People ? $people : null;
    }

    /**
     * The same delivery for a person with no lead. What a lead send does to the lead (the takeover,
     * the contacted status, the note of a failure, its stakeholders and followers) has nowhere to
     * be written. Why a send the provider or the consent check refused did not leave is on its
     * delivery, which is linked to the message; a contact that is gone or a company with no
     * connection never gets as far as a delivery, so that reason is only in what this returns (the
     * failed run of the rule).
     *
     * @param Collection<int, mixed> $files
     *
     * @return array{message: string, result: array<string, mixed>|null, delivered: bool, failed: bool}
     */
    private function deliverToPerson(
        People $people,
        string $content,
        Collection $files,
        ?string $title
    ): array {
        $recipient = MessageRecipient::fromMessage($this->message, $people);

        // Addressed to one of the person's contacts that is no longer theirs: never to another address.
        if ($recipient === null) {
            return $this->failed('The contact the message was addressed to is no longer on the person');
        }

        // Nothing stamps `communication` on a message this action sends, so a rule run twice on an
        // addressed message would reach the customer twice.
        if (Delivery::query()->where('message_id', $this->message->getId())->exists()) {
            return $this->skipped('The message was already handed to a provider');
        }

        $medium = $recipient->channel->value;
        $connection = $this->conversationConnection($medium);

        if ($connection === null
            && ! Communication::for($people->app, $people->company)->isReady($recipient->channel)
        ) {
            return $this->failed('The company has no ' . $medium . ' connection to send from');
        }

        $this->supersedeHeldDraft();

        try {
            $result = $this->sendToPerson(
                $people,
                $recipient,
                $this->bodyToSend($medium, $content),
                $title ?? Str::trimToNull($this->message->message['subject'] ?? null),
                $files,
                $connection
            );
        } catch (NothingToSendException $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->recordSent($content, $result);

        if ($result['success'] === false) {
            return $result['opted_out']
                ? $this->skipped('Recipient opted out of ' . $medium, $result)
                : $this->failed((string) $result['error'], $result);
        }

        if ($this->writtenByPerson && $this->message->user instanceof Users) {
            new FollowPeopleOnMessageAction($people, $this->message->user)->execute();
        }

        return [
            'message' => 'Message sent to person via ' . $medium,
            'result' => $result,
            'delivered' => true,
            'failed' => false,
        ];
    }

    /**
     * Through the one send a person is written to with, on the number the conversation is on. The
     * answer is in the shape a lead send gives, as far as this action reads it.
     *
     * @param Collection<int, mixed> $files
     *
     * @return array<string, mixed>
     */
    private function sendToPerson(
        People $people,
        MessageRecipient $recipient,
        string $body,
        ?string $subject,
        Collection $files,
        ?Connection $connection
    ): array {
        $send = new SendMessageToPeopleAction($people);
        $channel = $recipient->channel;
        $isEmail = $channel === ChannelTypeEnum::EMAIL;
        // Message::user is a UserFullTableName, not the Users a signature is read from.
        $writer = $this->writtenByPerson
            ? Users::where('id', $this->message->users_id)->notDeleted()->first()
            : null;
        $attachments = $files->pluck('url')->filter()->values()->all();
        $to = $isEmail
            ? $recipient->address()
            : $send->phoneNumber($recipient->address(), $channel);

        // A person who wrote the email signs it themselves, as on a lead's.
        $content = $isEmail
            ? new SendEmailToPeopleAction($people)->compose(
                message: $body,
                subject: $subject ?? 'Message from ' . $people->company->name,
                attachments: $attachments,
                template: EmailComposer::DEFAULT_TEMPLATE,
                options: new EmailOptions(trackOpens: true),
                signatureOwner: $writer,
                writtenByOwner: $writer !== null
            )
            : Content::text($body)->withAttachments($attachments);

        $delivery = $send->deliver(
            $channel,
            $to,
            $content,
            Sender::speaking(null, $writer),
            $connection?->account_key
        );

        return [
            'success' => $delivery?->wasAccepted() === true,
            // Unsubscribed with the carrier: refused, not a fault.
            'opted_out' => $delivery?->recipientOptedOut() === true,
            'channel' => $channel->value,
            'to' => $to,
            'people_id' => $people->getId(),
            'error' => $delivery?->error
                ?? $delivery?->error_code
                ?? 'The company has no ' . $channel->value . ' connection to send from',
            'provider' => $delivery?->provider,
            'provider_message_id' => $delivery?->external_id,
            'attempt_uuid' => $delivery?->uuid,
            'operation_id' => $delivery?->request_id,
        ];
    }

    /**
     * The placeholders' outcome goes on the message before its delivery is linked: from then on the
     * provider's events rewrite the message, and this copy of it would undo them.
     *
     * @param array<string, mixed> $result
     */
    private function recordSent(string $content, array $result): void
    {
        $outcome = ($result['success'] ?? true) === false
            ? []
            : LeadEmailPlaceholders::outcomeIn($content, $result['block_items'] ?? []);

        if ($outcome !== []) {
            $this->message->message = [...$this->message->getMessage(), LeadEmailPlaceholders::MESSAGE_KEY => $outcome];
            $this->message->saveQuietly();
        }

        new LinkDeliveryMessageAction($this->message)->execute($result);

        if ($outcome !== []) {
            // An accepted send is not pushed, and whoever has the conversation open still sees the placeholders.
            $this->message->channels->each(fn (Channel $channel) => ChannelMessageUpdatedEvent::dispatch(
                $this->message->id,
                $this->message->slug,
                $channel->id,
                $channel->slug,
                $channel->apps_id,
                $channel->entity_namespace,
                $channel->entity_id
            ));
        }
    }

    /**
     * The agent's held draft is superseded by what was just written.
     */
    private function supersedeHeldDraft(): void
    {
        $lastMessage = $this->channel->getLastMessage();
        if ($lastMessage && $lastMessage->isLocked() && strtolower((string) $lastMessage->messageType?->verb) !== 'note') {
            $this->channel->deleteLastMessageLocked();
        }
    }

    /**
     * The message as it leaves, marked as leaving: the first text of a conversation carries the
     * opt-out clause.
     */
    private function bodyToSend(string $medium, string $content): string
    {
        // A WhatsApp message written here comes back through the provider's webhook as our own;
        // the one that started it is hidden so the conversation shows it once.
        if ($this->message->messageType?->verb === ChannelCategoryEnum::WHATSAPP->value) {
            $this->message->is_public = 0;
            $this->message->save();
        }

        $this->message->addTag('engagement');

        // The clause alone is not a message: a text of nothing but placeholders is refused by the send.
        return $medium === LeadCommunicationChannelEnum::SMS->value && ! LeadEmailPlaceholders::isAllThereIs($content)
            ? SmsOptOutNoticeService::appendIfFirstOutbound($this->channel, $content, $this->message)
            : $content;
    }

    /**
     * The number this conversation is already on: the one the customer last wrote to, or we last
     * wrote from. Answering from the company's default would reach them from a number they do not
     * know. Only while it can still send, and never for email, where the address a person writes
     * from is not the mailbox an agent was written to on.
     */
    private function conversationConnection(string $medium): ?Connection
    {
        if ($medium === LeadCommunicationChannelEnum::EMAIL->value) {
            return null;
        }

        $last = $this->channel->messages()
            ->where('messages.id', '!=', $this->message->getId())
            ->where('messages.is_deleted', 0)
            ->whereNotNull('messages.message->communication->connection_id')
            ->where('messages.message->communication->channel', $medium)
            ->orderByDesc('messages.id')
            ->first();

        $connection = $last !== null ? Connection::forFiledMessage($last) : null;

        return $connection?->unavailableReason() === null ? $connection : null;
    }

    private function medium(): string
    {
        return match ($this->message->messageType?->verb) {
            ChannelCategoryEnum::WHATSAPP->value => LeadCommunicationChannelEnum::WHATSAPP->value,
            ChannelCategoryEnum::EMAIL->value,
            ChannelCategoryEnum::MAILGUN->value => LeadCommunicationChannelEnum::EMAIL->value,
            default => LeadCommunicationChannelEnum::SMS->value,
        };
    }

    /**
     * @param array<string, mixed>|null $result
     *
     * @return array{message: string, result: array<string, mixed>|null, delivered: bool, failed: bool}
     */
    private function notDelivered(
        Lead $lead,
        string $medium,
        string $content,
        string $reason,
        ?array $result = null
    ): array {
        $this->recordNotDeliveredNote(
            $lead,
            $medium,
            $content,
            $reason
        );

        return $this->failed($reason, $result);
    }

    private function recordNotDeliveredNote(
        Lead $lead,
        string $medium,
        string $content,
        string $reason
    ): void {
        new RecordLeadNoteAction($lead)->execute(
            "The {$medium} reply was not delivered to the customer: {$reason}. Message: \"{$content}\"",
            self::NOT_DELIVERED_TAG,
        );
    }

    /**
     * Not delivered and with no lead to note it on.
     *
     * @param array<string, mixed>|null $result
     *
     * @return array{message: string, result: array<string, mixed>|null, delivered: bool, failed: bool}
     */
    private function failed(string $reason, ?array $result = null): array
    {
        return ['failed' => true] + $this->skipped($reason, $result);
    }

    /**
     * @param array<string, mixed>|null $result
     *
     * @return array{message: string, result: array<string, mixed>|null, delivered: bool, failed: bool}
     */
    private function skipped(string $reason, ?array $result = null): array
    {
        return ['message' => $reason, 'result' => $result, 'delivered' => false, 'failed' => false];
    }
}
