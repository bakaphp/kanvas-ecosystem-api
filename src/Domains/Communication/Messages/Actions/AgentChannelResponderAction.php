<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Baka\Support\Str;
use Kanvas\Communication\Messages\DataTransferObject\InboundTurn;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Exceptions\InboundNotAnsweredException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Intelligence\Agents\Actions\BaseAgentChannelReplyAction;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Helpers\AttachmentPromptBuilder;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use Override;
use Throwable;

/**
 * An agent's answer to an inbound message, on the conversation the message arrived on. The medium,
 * the counterpart and the sending connection all come from the conversation; the reply is filed
 * first (and may be held for approval), then delivered by the facade on that same message.
 *
 * Whether the message may be answered at all is settled here, when the turn runs, for every path
 * that reaches it: the live turn and the one a support-mode lead's delay queued minutes earlier.
 */
class AgentChannelResponderAction extends BaseAgentChannelReplyAction
{
    public const string EMAIL_RECEIVED_EVENT = 'agent.email.received';

    public const string EMAIL_REPLIED_EVENT = 'agent.email.replied';

    private readonly InboundTurn $turn;

    /**
     * @param InboundTurn|null $turn when the caller cleared the message a moment ago to learn who
     *                               answers; read here otherwise
     *
     * @throws InboundNotAnsweredException when the connection is off, or is not this agent's to answer
     */
    public function __construct(
        Channel $channel,
        Message $message,
        Agent $agent,
        ?Session $session = null,
        ?InboundTurn $turn = null
    ) {
        // Ahead of the base constructor, which already acts on the lead (its follow-up, the
        // attachment descriptions): none of that is owed to a turn nobody answers.
        $this->turn = $turn ?? InboundTurn::of($message);

        if (! $this->turn->agent->is($agent)) {
            throw new InboundNotAnsweredException(
                'owner_changed',
                $this->turn->connection->account_key . ' is answered by another agent now'
            );
        }

        parent::__construct(
            $channel,
            $message,
            $agent,
            $session
        );

        // The reply is filed as the same kind of message it answers, so whatever reads a
        // conversation by type (the CRM's channel views, the delivery status jobs) finds both.
        $this->communicationChannel = $this->turn->medium->value;
        $this->messageTypeVerb = $message->messageType?->verb ?? $this->communicationChannel;
        // A text is answered in seconds; an email can wait for a person to read it first.
        $this->supportsHumanApproval = $this->isEmail();
    }

    #[Override]
    public function execute(array $params = []): array
    {
        $lead = $this->message->entity(Lead::class);

        // A closed burst is one turn: every text in it reaches the agent as a single prompt, and
        // every picture in it as an attachment. A picture sent without words is still a turn.
        $inboundText = Str::trimToNull($params['burst_text'] ?? null) ?? $this->message->message['content'] ?? null;
        $burstMessageIds = $params['burst_message_ids'] ?? [];
        ['text' => $prompt, 'images' => $images, 'documents' => $documents] = $this->inboundContent($inboundText, $burstMessageIds);

        if ($this->isEmail()) {
            // On top of the native blocks: the markers let an internal agent open a file with its tools.
            $prompt = $this->asEmailToOwnMailbox(AttachmentPromptBuilder::withFilesystemMarkers($prompt, $this->message->files));
        }

        // Before the turn, so an email whose turn fails is still on the record.
        $this->recordEmailReceived();

        $turn = fn (string $message): AgentChatKernel => new AgentChatKernel(
            agent: $this->agent,
            session: $this->session,
            message: $message,
            user: $this->message->company->getAiAgentUserOrFail(),
            currentLead: $lead instanceof Lead ? $lead : null,
            images: $images,
            documents: $documents,
            sourceChannel: $this->channel,
            sourceMessage: $this->message,
            persistConversation: false,
            // The fallback copy is written for staff, and an email would carry it to whoever wrote
            // in (a vendor got it, KANVAS-ECOSYSTEM-6GW). A failed email turn sends nothing and
            // fails the job instead.
            fallbackOnFailure: ! $this->isEmail(),
            burstMessageIds: $burstMessageIds,
        );
        ['text' => $answer, 'raw' => $response] = $this->replyFrom($turn, $prompt);

        // Before the reply is filed, so a reply held for approval stores the body it will ship.
        $text = $this->prepareReply($answer);

        $reply = $this->createMessage(
            $text,
            $this->turn->recipient,
            $this->message,
            $this->channel,
            $this->turn->connection->account_key,
            rawResponse: $response
        );

        $reply->addMessage([DeliverAgentReplyAction::ANSWERS_KEY => $this->message->getId()]);
        $this->recordEmailReplied($reply);

        // A reply held for approval ships from the same action once a person approves it.
        if (! $reply->is_locked) {
            new DeliverAgentReplyAction($this->message, $reply, $this->agent)->execute();
        }

        return [
            'message' => $prompt,
            'responseText' => $response,
            'response' => $text,
        ];
    }

    /**
     * A customer who writes to us cold still gets the opt-out clause on our first text.
     */
    private function prepareReply(string $text): string
    {
        return in_array($this->turn->medium, [ChannelTypeEnum::SMS, ChannelTypeEnum::MMS], true)
            ? SmsOptOutNoticeService::appendIfFirstOutbound($this->channel, $text)
            : $text;
    }

    /**
     * The body alone reads like a chat message. A company line is left as written: its agents are
     * tuned on the bare text.
     */
    private function asEmailToOwnMailbox(string $prompt): string
    {
        $mailbox = $this->turn->connection;

        if (! $this->isEmailToOwnMailbox()) {
            return $prompt;
        }

        $subject = InboundTurn::subjectOf($this->message);

        return sprintf(
            "[Email from %s to your own address %s%s.%s]\n\n%s",
            $this->turn->recipient,
            $mailbox->account_key,
            $subject !== null ? ', subject "' . $subject . '"' : '',
            // A customer-facing agent is told what goes back by the decision it is asked for.
            $this->agent->conversesWithCustomer() ? '' : ' Your answer is emailed back to them as you write it.',
            $prompt
        );
    }

    private function recordEmailReceived(): void
    {
        if (! $this->emailGoesOnTheAgentLedger()) {
            return;
        }

        $this->appendEmailEvent(
            self::EMAIL_RECEIVED_EVENT,
            $this->message,
            [
                'from' => $this->turn->recipient,
                'from_users_id' => $this->message->entity(Users::class)?->getId(),
            ]
        );
    }

    private function recordEmailReplied(Message $reply): void
    {
        if (! $this->emailGoesOnTheAgentLedger()) {
            return;
        }

        $this->appendEmailEvent(
            self::EMAIL_REPLIED_EVENT,
            $reply,
            [
                'to' => $this->turn->recipient,
                'answers_message_id' => $this->message->getId(),
                'held_for_approval' => (bool) $reply->is_locked,
            ]
        );
    }

    /**
     * An email turn is one thread on one surface: without a ledger entry the agent asked about it in
     * Slack or the web chat has no record it was written to. Only an internal agent's own mailbox: a
     * company line or a customer-facing agent would write one per customer email.
     */
    private function emailGoesOnTheAgentLedger(): bool
    {
        return $this->isEmailToOwnMailbox() && ! $this->agent->conversesWithCustomer();
    }

    /**
     * The event carries the message it is about, not its text.
     *
     * @param array<string, mixed> $payload
     */
    private function appendEmailEvent(string $eventType, Message $message, array $payload): void
    {
        try {
            new AppendEventAction(new EventData(
                app: $this->agent->app,
                company: $this->agent->company,
                sourceDomain: 'Communication',
                eventType: $eventType,
                status: EventStatusEnum::SUCCESS,
                sourceEntityType: Message::class,
                sourceEntityId: $message->getId(),
                actorType: 'Agent',
                actorId: $this->agent->getId(),
                payload: [
                    'message_id' => $message->getId(),
                    'mailbox' => $this->turn->connection->account_key,
                    'subject' => InboundTurn::subjectOf($this->message),
                    'channel_id' => $this->channel->getId(),
                    'session_id' => $this->session?->getId(),
                    ...$payload,
                ],
            ))->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function isEmailToOwnMailbox(): bool
    {
        return $this->isEmail() && $this->turn->connection->isPersonalAddressOf($this->agent);
    }

    private function isEmail(): bool
    {
        return $this->turn->medium === ChannelTypeEnum::EMAIL;
    }
}
