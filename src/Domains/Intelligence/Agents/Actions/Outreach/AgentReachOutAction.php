<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions\Outreach;

use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Services\ConsentKeywordService;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Intelligence\Agents\DataTransferObject\AgentReachOutDecision;
use Kanvas\Intelligence\Agents\Exceptions\AgentReachOutNotSentException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Notifications\LeadNotification;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

/**
 * Outbound-first reach-out orchestrator: idempotency, source allowlist, AI-mode
 * mute, agent resolution, channel walk.
 *
 * The LLM prompt lives on the agent row (role / soul / instructions /
 * output_format) — not here.
 */
class AgentReachOutAction
{
    public const string NOT_SENT_TAG = 'agent-reach-out-not-sent';

    /**
     * @param array<string, mixed> $params
     * @param Agent|null $agent the agent a caller already holds; otherwise the one `agent_id`
     *                          names in the params, else the one with reach-out switched on
     */
    public function __construct(
        protected readonly Lead $lead,
        protected readonly array $params = [],
        protected readonly ?bool $deferDelivery = null,
        protected readonly ?Agent $agent = null,
    ) {
    }

    /**
     * Whether a result of this action means a message went out or is waiting to: every other
     * outcome (skipped, muted, already done, failed) left the lead untouched.
     *
     * @param array<string, mixed> $result
     */
    public static function reachedTheLead(array $result): bool
    {
        return ($result['channels_sent'] ?? []) !== [] || ($result['channels_scheduled'] ?? []) !== [];
    }

    /**
     * The one way to say an agent reached out: `agent-reached-out` on the lead, for what an outside
     * system needs to hear (a CRM timing the dealer's answer, SalesAssist's legacy channels), each a
     * rule its integration declares. The reach-out names no vendor. A result that reached nobody is
     * not announced.
     *
     * @param array<string, mixed> $result what this action returned
     */
    public static function announceReachOut(Lead $lead, Agent $agent, array $result): void
    {
        if (! self::reachedTheLead($result)) {
            return;
        }

        $lead->fireWorkflow(
            WorkflowEnum::AGENT_REACHED_OUT->value,
            true,
            [
                'app' => $lead->app,
                'company' => $lead->company,
                'agent_id' => $agent->getId(),
                'message_id' => (int) ($result['message_ids_sent'][0] ?? 0),
                'message_ids_sent' => array_map('intval', $result['message_ids_sent'] ?? []),
                'message_ids_scheduled' => array_map('intval', $result['message_ids_scheduled'] ?? []),
            ]
        );
    }

    /**
     * How a run that wrote to nobody shows in the workflow history: a decline is a skipped run, a
     * reach-out that failed on every channel a failed one. Null leaves the run as it is, which
     * includes a decline that came after a message had already left.
     *
     * @param array<string, mixed> $result what this action returned
     */
    public static function workflowStatusOf(array $result): ?StatusEnum
    {
        return match ($result['status'] ?? null) {
            AgentReachOutConfigEnum::STATUS_SKIPPED => ($result['declined'] ?? false) ? StatusEnum::SKIPPED : null,
            AgentReachOutConfigEnum::STATUS_FAILED => StatusEnum::FAILED,
            default => null,
        };
    }

    /**
     * @return array<string, mixed> with `agent_id` once an agent was resolved
     */
    public function execute(): array
    {
        $allowResend = (bool) ($this->params['allow_resend'] ?? false);

        $status = (string) $this->lead->get(AgentReachOutConfigEnum::STATUS->value);
        if ($status === AgentReachOutConfigEnum::STATUS_SENT && ! $allowResend) {
            return ['message' => 'Already reached out', 'status' => $status];
        }
        if ($status === AgentReachOutConfigEnum::STATUS_SCHEDULED && ! $allowResend) {
            return ['message' => 'Reach-out already scheduled', 'status' => $status];
        }
        if ($status === AgentReachOutConfigEnum::STATUS_IN_PROGRESS) {
            return ['message' => 'Reach-out already in flight (concurrent)', 'status' => $status];
        }

        // Only reach out to open leads (named status). A lead already closed
        // (won/lost/inactive) must not receive an outbound agent touch even if a
        // workflow rule re-fires CREATED on it.
        if (! $this->lead->isOpen()) {
            return $this->skip('lead_not_active', 'Lead is not active');
        }

        // Whoever wrote in is answered in that conversation, by the agent that owns the number. A
        // first message on top of it is a second answer, and by text whatever they wrote on.
        if ((bool) $this->lead->get(LeadConfigurationEnum::OPENED_FROM_CONVERSATION->value)) {
            return $this->skip('conversation_already_open', 'Lead was opened from a conversation');
        }

        $allowlist = (array) ($this->params['lead_source_allowlist'] ?? []);
        if ($allowlist !== []) {
            $source = strtolower((string) ($this->lead->source?->name ?? ''));
            if (! in_array($source, array_map('strtolower', $allowlist), true)) {
                $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_SKIPPED);
                $this->lead->set(AgentReachOutConfigEnum::REASON->value, 'source_not_allowed:' . $source);

                return ['message' => 'Lead source not in allowlist', 'source' => $source];
            }
        }

        if ($this->lead->isAiMuted()) {
            $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_MUTED);

            return ['message' => 'Lead AI mode is off', 'status' => 'muted'];
        }

        // The flag first: a prospect who asked to stop is never cold-reached, whatever the
        // description says.
        if ((bool) $this->lead->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value)
            || (bool) $this->lead->people?->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value)
        ) {
            return $this->skip('do_not_contact', 'Lead is flagged do-not-contact');
        }

        // Humans also drop free-text like "do not reach out" / "no llamar" in the lead
        // description; honor it before spending an agent turn on the lead.
        if ($this->descriptionRequestsNoContact()) {
            return $this->skip('do_not_contact', 'Lead description requests no contact');
        }

        $agent = $this->agent ?? (
            isset($this->params['agent_id'])
                ? Agent::getById((int) $this->params['agent_id'], $this->lead->app)
                : Agent::forNewLeads($this->lead->app, $this->lead->company)
        );

        if ($agent === null) {
            throw new ValidationException(sprintf(
                'No agent reaches out to new leads for lead #%d. Switch it on for an agent '
                . '(reach_out_config.new_leads) or pass agent_id in the workflow rule params.',
                $this->lead->getId(),
            ));
        }

        $agentId = $agent->getId();

        $channels = new ResolveLeadChannelPreferencesAction($this->lead)->execute();
        if ($channels === []) {
            return [
                ...$this->skip('no_contact_info', 'Lead has no usable contact info'),
                'agent_id' => $agentId,
            ];
        }

        $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_IN_PROGRESS);

        /** @var array<string, Message> $outbounds the message this run filed for each channel */
        $outbounds = [];
        $errors = [];
        $declined = null;
        $unreadAnswer = false;
        $deferDelivery = $this->deferDelivery ?? $this->lead->isAiSupport();

        foreach ($channels as $pair) {
            try {
                $outbounds[$pair['channel_type']] = new AgentReachOutOnChannelAction(
                    lead: $this->lead,
                    agent: $agent,
                    channelType: $pair['channel_type'],
                    recipient: $pair['recipient'],
                    deferDelivery: $deferDelivery,
                    from: isset($this->params['from']) ? (string) $this->params['from'] : null,
                )->execute();
            } catch (AgentReachOutNotSentException $e) {
                $this->keepUnsentAnswer($pair['channel_type'], $e);

                // A decision not to write to this customer is about the customer, not the channel.
                if ($e->decision !== null) {
                    $declined = $e->decision;

                    break;
                }

                $unreadAnswer = true;
                $errors[$pair['channel_type']] = $e->getMessage();
            } catch (Throwable $e) {
                report($e);
                $errors[$pair['channel_type']] = $e->getMessage();
            }
        }

        $decline = [];

        if ($declined !== null) {
            $outbounds = $this->withdrawWhatHasNotLeft($outbounds);
            $decline = $this->declined($agent, $declined, array_keys($outbounds));
        }

        if ($outbounds === []) {
            if ($declined !== null) {
                return [
                    ...$this->skip('agent_declined: ' . $declined->reason, 'The agent declined to reach out'),
                    ...$decline,
                    'agent_id' => $agentId,
                ];
            }

            $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_FAILED);
            $this->lead->set(AgentReachOutConfigEnum::LAST_ERROR->value, json_encode($errors));

            if ($unreadAnswer) {
                $this->tellTheOwner(
                    $agent,
                    'what it answered was not a message to send. Its answer is on the lead as a private note.'
                );
            }

            return [
                'message' => 'All channels failed',
                'status' => AgentReachOutConfigEnum::STATUS_FAILED,
                'errors' => $errors,
                'agent_id' => $agentId,
            ];
        }

        $this->lead->moveToNextPipelineStage();

        $reached = array_keys($outbounds);
        $idsOf = fn (array $messages): array => array_values(array_map(
            fn (Message $outbound): int => (int) $outbound->getId(),
            $messages
        ));

        // After a decline only what already left is here, whatever the run set out to do.
        if ($deferDelivery && $declined === null) {
            $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_SCHEDULED);
            $this->lead->set(AgentReachOutConfigEnum::CHANNELS_SENT->value, []);

            return [
                'message' => 'Reach-out scheduled for support mode',
                'status' => AgentReachOutConfigEnum::STATUS_SCHEDULED,
                'agent_id' => $agentId,
                'channels_scheduled' => $reached,
                'message_ids_scheduled' => $idsOf($outbounds),
                'message_ids_sent' => [],
                'delay_minutes' => (int) ($this->lead->company->get(
                    CompanyConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value
                ) ?? 60),
                'errors' => $errors,
            ];
        }

        $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_SENT);
        $this->lead->set(AgentReachOutConfigEnum::SENT_AT->value, now()->toDateTimeString());
        $this->lead->set(AgentReachOutConfigEnum::CHANNELS_SENT->value, $reached);

        return [
            'message' => 'Reach-out sent',
            'status' => AgentReachOutConfigEnum::STATUS_SENT,
            'agent_id' => $agentId,
            'channels_sent' => $reached,
            // An email held for a person's approval is on a channel reached, and has not left.
            'message_ids_sent' => $idsOf(array_filter(
                $outbounds,
                fn (Message $outbound): bool => ! $outbound->isLocked()
            )),
            'message_ids_scheduled' => [],
            'errors' => $errors,
            ...$decline,
        ];
    }

    /**
     * The agent decided this customer should not be written to: the owner hears why. A message that
     * already left on an earlier channel cannot be recalled, so the owner is told that too. Follow-up
     * stays as it was unless the customer asked not to be contacted: any other reason (nothing to
     * offer yet, a person should call first) is about this message, not about the lead.
     *
     * @param list<string> $alreadySentOn the channels a message had left on before the decline
     *
     * @return array{declined: true, reason: string, follow_up_turned_off: bool}
     */
    private function declined(Agent $agent, AgentReachOutDecision $decision, array $alreadySentOn): array
    {
        $followUpTurnedOff = $decision->customerAskedNoContact
            && ! new LeadFollowUpEligibilityService()->aiFollowUpDisabled($this->lead);

        if ($followUpTurnedOff) {
            new ApplyAiModeAction($this->lead, TriggersEnum::FOLLOW_UP_OFF->value)->execute();
        }

        $this->tellTheOwner(
            $agent,
            $decision->reason
                . ($followUpTurnedOff ? ' Follow-up was turned off for this lead.' : '')
                . ($alreadySentOn !== []
                    ? ' The ' . implode(' and ', $alreadySentOn) . ' message had already gone out.'
                    : '')
        );

        return [
            'declined' => true,
            'reason' => (string) $decision->reason,
            'follow_up_turned_off' => $followUpTurnedOff,
        ];
    }

    /**
     * A decline is for the lead, whichever channel it came on. A message still held, for support
     * mode's delay or for a person's approval, is taken back so it cannot go out later; one that
     * already left stays.
     *
     * Read again under a row lock, not from the instance this run filed: the turn that declined took
     * its time, and a held draft can be delivered or approved meanwhile. Deleted the normal way, so
     * a conversation that showed the draft as its last message shows the one before it.
     *
     * @param array<string, Message> $outbounds
     *
     * @return array<string, Message> the messages that had already left, as they are now
     */
    private function withdrawWhatHasNotLeft(array $outbounds): array
    {
        $left = [];

        foreach ($outbounds as $channel => $outbound) {
            $stillThere = $outbound->getConnection()->transaction(function () use ($outbound): ?Message {
                $current = Message::query()->whereKey($outbound->getKey())->lockForUpdate()->first();

                if ($current?->isLocked()) {
                    $current->delete();

                    return null;
                }

                return $current;
            });

            if ($stillThere !== null) {
                $left[$channel] = $stillThere;
            }
        }

        return $left;
    }

    /**
     * What the agent wrote in place of a message, kept where the people who work the lead read it.
     * A note and not a private row of the channel: the agent's history replays every row of a
     * channel type as something it said to the customer, and never a note.
     */
    private function keepUnsentAnswer(string $channel, AgentReachOutNotSentException $notSent): void
    {
        new RecordLeadNoteAction($this->lead)->execute(
            body: sprintf('First %s message not sent. %s', $channel, $notSent->getMessage())
                . ($notSent->decision === null ? ' It wrote: "' . $notSent->answer . '"' : ''),
            tag: self::NOT_SENT_TAG,
            isPublic: false,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
        );
    }

    private function tellTheOwner(Agent $agent, string $why): void
    {
        try {
            new NotifyLeadStakeholdersService(
                $this->lead,
                new LeadNotification(
                    lead: $this->lead,
                    message: sprintf(
                        '%s did not send a first message to %s: %s',
                        $agent->name,
                        $this->lead->people?->name ?? 'this lead',
                        $why
                    ),
                    enabledChannels: ['mail', 'push'],
                    title: 'First message not sent',
                )
            )->owner();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Staff type do-not-contact intent straight into the lead description ("do not reach out",
     * "no llamar"). Same matcher the inbound channels use — see ConsentKeywordService.
     */
    private function descriptionRequestsNoContact(): bool
    {
        return ConsentKeywordService::matchesNoContactPhrase((string) $this->lead->description);
    }

    /**
     * @return array{message: string, status: string}
     */
    private function skip(string $reason, string $message): array
    {
        $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_SKIPPED);
        $this->lead->set(AgentReachOutConfigEnum::REASON->value, $reason);

        return ['message' => $message, 'status' => 'skipped'];
    }
}
