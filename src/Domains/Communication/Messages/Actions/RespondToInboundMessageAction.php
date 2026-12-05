<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Baka\Support\Str;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\DataTransferObject\InboundTurn;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Exceptions\InboundNotAnsweredException;
use Kanvas\Communication\Support\MessageReaction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Exceptions\AgentMessageNotSentException;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Traits\HandlesSupportModeDelayedResponseTrait;
use Kanvas\Intelligence\Sessions\Actions\CreateSessionAction;
use Kanvas\Intelligence\Sessions\DataTransferObject\Session;
use Kanvas\Intelligence\Sessions\Models\Session as SessionModel;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * The answer to an inbound message, by the agent that owns the number or mailbox it arrived on.
 * Who answers is read off the connection, never off a rule or a company setting: a connection
 * nobody owns is filed and left alone. Whether it may be answered is the responder's to say; this
 * opens the agent's session with the counterpart and lets a support-mode lead's salesperson go first.
 */
final class RespondToInboundMessageAction
{
    use HandlesSupportModeDelayedResponseTrait;

    private const int MESSAGES_A_REACTION_CAN_QUOTE = 20;

    /**
     * @param array<string, mixed> $params `burst_text` when the turn is a closed burst
     */
    public function __construct(
        private readonly Channel $channel,
        private readonly Message $message,
        private readonly array $params = []
    ) {
    }

    /**
     * The turn the inbound pipeline runs. A message our side wrote, or one on a connection no agent
     * owns, is not a turn and is left as filed; a turn that was skipped leaves its reason on the
     * message as a tag, where the conversation shows it, like one the route would not answer.
     *
     * @return array<string, mixed>|null null when the message is not a turn at all
     */
    public function executeIfOwned(bool $waitForPerson = true): ?array
    {
        if (($this->message->message['from_me'] ?? false)
            || Connection::forFiledMessage($this->message)?->agent() === null
        ) {
            return null;
        }

        $result = $this->execute($waitForPerson);

        if (isset($result['reason'])) {
            $this->message->addTag('communication-' . $result['reason']);
        }

        return $result;
    }

    /**
     * @param bool $waitForPerson false for a turn that already waited for a person (a support-mode
     *                            turn handed to the number's new owner): it is answered now
     *
     * @return array<string, mixed> without a `response`, `message` says why nothing was sent, and
     *                              `reason` is its short code when the turn was skipped for good
     */
    public function execute(bool $waitForPerson = true): array
    {
        try {
            $turn = InboundTurn::of($this->message);
            $session = $this->session($turn->agent);
        } catch (InboundNotAnsweredException $skipped) {
            return $this->skipped($skipped);
        }

        if ($this->isReactionToOurMessage($turn->medium)) {
            return $this->skipped(new InboundNotAnsweredException(
                'reaction',
                'A reaction to a message we sent, which nobody answers'
            ));
        }

        $lead = $waitForPerson ? $this->message->entity(Lead::class) : null;

        if ($lead instanceof Lead) {
            $delayedResponse = $this->handleSupportModeDelayedResponse(
                lead: $lead,
                channel: $this->channel,
                message: $this->message,
                app: $this->message->app,
                defaultAgentId: $turn->agent->getId(),
                channelAgentMapping: [],
                chatJid: null,
                params: $this->params,
                actionClass: AgentChannelResponderAction::class,
                session: $session
            );

            if ($delayedResponse !== null) {
                return $delayedResponse;
            }
        }

        try {
            return new AgentChannelResponderAction(
                $this->channel,
                $this->message,
                $turn->agent,
                $session,
                $turn
            )->execute($this->params);
        } catch (AgentReplySkippedException | ValidationException $skipped) {
            return $this->skipped($skipped);
        }
    }

    /**
     * A thumbs-up on one of our texts arrives as a text quoting it. Answered like a message, the
     * agent reads its own words coming back approved; it once took that for a person signing off a
     * draft and reported to "them" on the customer's thread. Gmail mails a reaction as a reply, which
     * threading already ties to the mail it reacts to.
     */
    private function isReactionToOurMessage(ChannelTypeEnum $medium): bool
    {
        $text = Str::trimToNull($this->params['burst_text'] ?? null) ?? $this->message->contentText();

        if ($medium === ChannelTypeEnum::EMAIL) {
            return MessageReaction::isEmailReaction($text);
        }

        $ours = $this->channel->messages()
            ->where('messages.id', '<', $this->message->getId())
            ->orderByDesc('messages.id')
            ->limit(self::MESSAGES_A_REACTION_CAN_QUOTE)
            ->get()
            ->filter(fn (Message $message): bool => (bool) ($message->message['from_me'] ?? false))
            ->map(fn (Message $message): string => $message->contentText());

        return MessageReaction::isReactionTo($text, $ours);
    }

    /**
     * The conversation is the person's; the lead, when there is one, is context on it. A colleague
     * who wrote to the agent's own address is neither.
     */
    private function session(Agent $agent): SessionModel
    {
        $counterpart = $this->message->entity(People::class)
            ?? $this->message->entity(Lead::class)?->people
            ?? $this->message->entity(Users::class)
            ?? throw new InboundNotAnsweredException(
                'no_counterpart',
                'The message is not filed on a person, a lead or a user'
            );

        return new CreateSessionAction(
            Session::from([
                'app' => $this->message->app,
                'company' => $this->channel->company,
                'channel' => $this->channel,
                'entity_namespace' => $counterpart::class,
                'entity_id' => (string) $counterpart->getKey(),
                'canal_id' => $this->message->message['chat_jid'] ?? null,
                'user' => [
                    'name' => $counterpart instanceof People
                        ? $counterpart->getName()
                        : trim($counterpart->firstname . ' ' . $counterpart->lastname),
                    'id' => $counterpart->getId(),
                    'email' => $counterpart instanceof People
                        ? $counterpart->getEmails()->first()?->value
                        : $counterpart->email,
                ],
                'agent' => $agent,
            ])
        )->execute();
    }

    /**
     * @return array{message: string, entity: null, reason: string}
     */
    private function skipped(AgentReplySkippedException|ValidationException $skipped): array
    {
        return [
            'message' => $skipped->getMessage(),
            'entity' => null,
            // A closed set, because the message is tagged with it: what is raised below this domain
            // carries ids in its sentence and has no code of its own.
            'reason' => match (true) {
                $skipped instanceof InboundNotAnsweredException => $skipped->reason,
                $skipped instanceof AgentMessageNotSentException => $skipped->reason,
                $skipped instanceof AgentReplySkippedException => 'agent_skipped',
                default => 'turn_refused',
            },
        ];
    }
}
