<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Outreach;

use Baka\Support\Str;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\RespondIO\Enums\MessageTypeEnum as RespondIoMessageTypeEnum;
use Kanvas\Connectors\Twilio\Enums\MessageTypeEnum as TwilioMessageTypeEnum;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\ChatHistory\SentAt;
use Kanvas\Intelligence\Agents\DataTransferObject\AgentSendDecision;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Social\Enums\ChannelCategoryEnum;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Workflow\Enums\WorkflowEnum;

/**
 * One reach-out turn for one channel: kernel → persist → ship. The outbound
 * lands on three channels (per-recipient slug, lead-channel, people-channel) —
 * canonical sales-agent pattern so the People profile and the deal view both
 * see it. Outbound-first sibling of the inbound BaseAgentChannelReplyAction.
 */
class AgentReachOutOnChannelAction
{
    private ?string $refusal = null;

    public function __construct(
        protected readonly Lead $lead,
        protected readonly Agent $agent,
        protected readonly string $channelType,
        protected readonly string $recipient,
        protected readonly bool $deferDelivery = false,
        protected readonly ?string $from = null,
        protected readonly bool $mayDecline = true,
        protected readonly ?string $instruction = null,
        protected readonly array $tags = ['agent-reach-out', 'first-touch', 'first-message'],
        protected readonly ?Message $sentOnAnotherChannel = null,
    ) {
    }

    /**
     * Why the provider did not take the send. Null when it did, and for a draft held for approval.
     * The message is filed either way, so a caller that falls back to another channel reads this.
     */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    public function execute(): Message
    {
        /** @var Companies $company */
        $company = $this->lead->company;
        $aiAgentUser = $company->getAiAgentUserOrFail();

        [$channel, $session] = new BootstrapChannelForLeadAction(
            $this->lead,
            $this->channelType,
            $this->recipient,
            $this->agent,
        )->execute();

        // The agent's role / soul / instructions / output_format columns are the system
        // prompt; this user-turn is just the action trigger.
        $ask = fn (string $message): string => new AgentChatKernel(
            agent: $this->agent,
            session: $session,
            message: $message,
            user: $aiAgentUser,
            currentLead: $this->lead,
            sourceChannel: $channel,
            sourceMessage: null,
            persistConversation: false,
            // The trigger is our instruction, not the lead's words. Saved to memory it reads as
            // "User: Send the first reach-out sms…", and a later turn that recalls it can take it
            // as a fresh request. The sent message is still stored on the lead by createMessage().
            privateUserTurn: true,
        )->execute();

        $trigger = $this->buildTriggerMessage();
        $decision = AgentSendDecision::settle($trigger, $ask($trigger), $ask, $this->mayDecline);
        $responseText = (string) $decision->message;

        // Email needs a real subject as the mail title. Prefer the decision's `subject`; fall
        // back to a legacy in-body `Subject: ...` line for agents that put it there.
        $emailSubject = null;
        if ($this->isEmail()) {
            $emailSubject = $decision->subject;

            if ($emailSubject === null) {
                $parsed = ChatHelper::extractEmailSubjectAndBody($responseText);
                $emailSubject = $parsed['subject'];
                $responseText = $parsed['body'];
            }

            // Later touches reuse this subject (as "Re: ...") so they thread under this email.
            $this->lead->anchorEmailThread($emailSubject);
        }

        // A first message is the first touch by construction, so it skips the first-outbound gate: its
        // $channel is the cross-protocol People channel, where a prior email would wrongly suppress it.
        // A caller's own instruction writes to someone already contacted, so the gate applies there.
        // Applied before persisting so deferDelivery locks the body it ships.
        if ($this->channelType === ChannelCategoryEnum::SMS->value) {
            $responseText = $this->instruction === null
                ? SmsOptOutNoticeService::appendTo($responseText)
                : SmsOptOutNoticeService::appendIfFirstOutbound($channel, $responseText);
        }

        $messageTypeVerb = $this->resolveMessageTypeVerb();
        $type = MessageTypeService::getOrCreate($this->lead->app, $messageTypeVerb);

        $awaitsApproval = ! $this->deferDelivery
            && $this->isEmail()
            && $company->requiresAgentHumanApproval();

        $createMessage = new CreateMessageAction(
            new MessageInput(
                app: $this->lead->app,
                company: $company,
                user: $aiAgentUser,
                message: AiChatMessagePayload::from([
                    'content' => $responseText,
                    'from_me' => true,
                    'from_ia' => true,
                    'session_id' => $session->uuid,
                    'agent_id' => (int) $this->agent->getId(),
                    'raw_data' => $responseText,
                    'message_id' => '--',
                    'chat_jid' => $this->recipient,
                ])->toArray(),
                is_public: $this->deferDelivery ? 0 : 1,
                tags: array_values(array_filter([
                    $this->recipient,
                    ...$this->tags,
                    $this->deferDelivery ? 'agent-reach-out-delayed' : null,
                ])),
                type: $type,
                // Held from the start: joining a channel announces a message that is not locked.
                is_locked: (int) ($this->deferDelivery || $awaitsApproval),
            )
        );
        $createMessage->runWorkflow = false;
        $outbound = $createMessage->execute();

        $outbound->set('communicationChannel', $this->channelType);
        // SendDelayMessageCommand sends a held draft from this value, so it has to be the agent's number.
        $outbound->set(
            'from_number',
            $this->channelType === LeadCommunicationChannelEnum::SMS->value
                ? ($this->agent->smsPhoneNumber() ?? $this->from)
                : $this->from
        );
        $outbound->set('title', $emailSubject);
        // $channel is the master People channel. addMessage() handles the channel pivot;
        // the polymorphic People entity link (used by history loaders) needs an explicit
        // addEntity.
        $channel->addMessage($outbound);
        if ($this->lead->people !== null) {
            $outbound->addEntity($this->lead->people);
        }

        new LeadChannelService()->attachMessageToLeadChannel(
            $outbound,
            $this->lead,
            $this->lead->app,
            $company,
            $aiAgentUser,
        );

        if (! $this->deferDelivery) {
            $outbound->fireWorkflow(
                WorkflowEnum::CREATED->value,
                true,
                ['app' => $this->lead->app],
            );
        }

        // Deliver via the canonical Lead-level dispatcher (SMS/email/WhatsApp/voice),
        // unless the draft is held for human approval.
        if (! $outbound->isLocked()) {
            $providerResponse = new SendMessageToLeadAction($this->lead)
                ->withEmailTemplate(AgentReachOutConfigEnum::EMAIL_TEMPLATE)
                ->execute(
                    channel: $this->channelType,
                    message: $responseText,
                    from: $this->from,
                    title: $emailSubject,
                    signature: false,
                    files: null,
                    to: $this->recipient,
                    fromAgent: $this->agent,
                );
            new LinkDeliveryMessageAction($outbound)->execute($providerResponse);

            if (($providerResponse['success'] ?? true) === false) {
                $this->refusal = (string) ($providerResponse['error'] ?? 'The provider refused the send');
            }
        }

        return $outbound;
    }

    /**
     * The opening sentence of a first message is fixed: tenant prompts are written against it. A caller
     * with its own reason to write (a missed appointment) passes the instruction instead.
     */
    private function buildTriggerMessage(): string
    {
        if ($this->instruction !== null) {
            return $this->instruction . ' ' . AgentSendDecision::instruction($this->isEmail(), $this->mayDecline);
        }

        return sprintf(
            'Send the first reach-out %s message to this lead now. Use get_lead_ref to load context. ',
            $this->channelType,
        ) . $this->whatThisLeadIs()
            . $this->whatWasAlreadySent()
            . AgentSendDecision::instruction($this->isEmail(), $this->mayDecline);
    }

    /**
     * Each channel is its own turn and keeps no conversation: without this the email is written
     * blind to the text filed a second earlier, and the two can disagree on the day or the hours.
     */
    private function whatWasAlreadySent(): string
    {
        $text = Str::trimToNull($this->sentOnAnotherChannel?->contentText());

        if ($text === null) {
            return '';
        }

        $channel = Str::trimToNull((string) $this->sentOnAnotherChannel->get('communicationChannel'));

        return sprintf(
            'A moment ago you wrote this lead%s: "%s". This message must agree with it: the same facts, '
            . 'the same day and time for when the team will follow up. Do not contradict it, and leave out '
            . 'its opt-out line, which is for texts only. It may not have reached them yet, so this message '
            . 'has to stand on its own: do not refer to the earlier one. ',
            $channel !== null ? ' by ' . $channel : '',
            $text,
        );
    }

    /**
     * The history is the person's, across every lead they had, and a new lead has no message of its
     * own yet: without this the agent reads what the person said on an earlier lead as their answer
     * to this one (one refused to write to a person who had come back a month after saying no).
     */
    private function whatThisLeadIs(): string
    {
        $opened = SentAt::of($this->lead->created_at, $this->lead->company->getTimezone());
        $source = Str::trimToNull($this->lead->source?->name);

        $facts = 'This lead was opened ' . $opened . ($source !== null ? ' from "' . $source . '"' : '') . '. ';

        $hasOtherLeads = $this->lead->people?->leads()
            ->where('id', '!=', $this->lead->getId())
            ->exists() ?? false;

        return $hasOtherLeads
            ? $facts . 'Messages marked as an earlier lead are from before it was opened: they are what you '
                . 'know about this person, and this lead is a new request from them. '
            : $facts;
    }

    private function isEmail(): bool
    {
        return $this->channelType === ChannelCategoryEnum::EMAIL->value;
    }

    /** Match the verb the inbound responder uses so history loaders find both. */
    private function resolveMessageTypeVerb(): string
    {
        return match ($this->channelType) {
            ChannelCategoryEnum::WHATSAPP->value => ChannelCategoryEnum::WHATSAPP->value,
            ChannelCategoryEnum::SMS->value => TwilioMessageTypeEnum::SMS->value,
            ChannelCategoryEnum::EMAIL->value => ChannelCategoryEnum::MAILGUN->value,
            ChannelCategoryEnum::RESPONDIO->value => RespondIoMessageTypeEnum::TEXT->value,
            default => 'text',
        };
    }
}
