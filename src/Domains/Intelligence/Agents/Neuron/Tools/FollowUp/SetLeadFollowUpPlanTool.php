<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ChangesLeads;
use Kanvas\Intelligence\FollowUp\Actions\SetLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpConfig;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Jobs\LeadFollowUpJob;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\FollowUp\Services\LeadOutboundChannelResolver;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * A person's own drip on one lead, run by the follow-up engine rather than by scheduled agent wakes:
 * the engine owns the stop on reply, the opt-outs, the attempt cap and the lead's activity record,
 * and the follow-up agent writes each message from the person's prompt.
 * The recipient is never a parameter; the engine resolves the number or address from the lead's
 * contacts, so the person cannot point the message anywhere else.
 */
#[AgentTool(name: 'Set Lead Follow-up Plan', category: 'crm')]
class SetLeadFollowUpPlanTool extends Tool implements RequiresSystemAgent
{
    use ChangesLeads;
    use ReportsToolOutcome;
    use TrackByInputs;

    private const array CHANNELS = [
        LeadCommunicationChannelEnum::SMS,
        LeadCommunicationChannelEnum::EMAIL,
        LeadCommunicationChannelEnum::WHATSAPP,
    ];

    protected string $name = 'set_lead_follow_up_plan';

    protected ?string $description = 'Set up a custom follow-up for one or several leads on the person\'s behalf: one channel, every N hours, up to '
        . 'a number of attempts, stopping as soon as the lead replies. You pass a prompt, not a finished text: the '
        . 'follow-up agent writes each message from it and from the conversation so far, under the company\'s own '
        . 'follow-up rules. Use it whenever someone asks for several messages to a lead over time: "follow up with '
        . 'this lead for 7 days", "run a 3-day email campaign on this lead", "text them daily until they answer". '
        . 'Never schedule those as tasks for yourself. It is also how to send ONE message to a lead later ("text her '
        . 'at noon", "email him tomorrow at 9"): max_attempts=1 with start_at; it goes out on the first hourly pass at or after start_at. '
        . 'Any lead owner can use it, no administrator needed. It replaces the stage\'s automatic follow-up for '
        . 'that lead while it runs. Once it has sent all its messages, follow-up is switched off for the lead and the person '
        . 'is asked whether the regular follow-up should continue. A plan already running on the lead, or a lead with follow-up '
        . 'switched off, is asked about first (confirmation_required).';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            ...$this->leadProperties(),
            new ToolProperty(
                name: 'channel',
                type: PropertyType::STRING,
                description: 'sms, email or whatsapp.',
                required: true,
            ),
            new ToolProperty(
                name: 'prompt',
                type: PropertyType::STRING,
                description: 'Instructions for the follow-up agent, written to it: what the person wants these messages to '
                    . 'say or achieve, what was agreed with the customer, what to mention on which message, and any exact '
                    . 'wording they insist on. Not the message itself.',
                required: true,
            ),
            new ToolProperty(
                name: 'every_hours',
                type: PropertyType::INTEGER,
                description: 'Hours between messages. Empty means 24.',
                required: false,
            ),
            new ToolProperty(
                name: 'max_attempts',
                type: PropertyType::INTEGER,
                description: 'How many messages at most. Empty means 7; the cap is 30.',
                required: false,
            ),
            new ToolProperty(
                name: 'start_at',
                type: PropertyType::STRING,
                description: 'When the first message goes out, as "YYYY-MM-DD HH:MM" in the company\'s local time. '
                    . 'Empty means at the next hourly pass.',
                required: false,
            ),
            new ToolProperty(
                name: 'stop_on_reply',
                type: PropertyType::BOOLEAN,
                description: 'Stop as soon as the lead replies on any channel. Empty means true.',
                required: false,
            ),
            $this->confirmationTokenProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $channel,
        string $prompt,
        ?int $lead_id = null,
        ?string $lead_ids = null,
        ?int $every_hours = null,
        ?int $max_attempts = null,
        ?string $start_at = null,
        ?bool $stop_on_reply = null,
        ?string $confirmation_token = null,
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('follow-up plan');
        }

        $channelEnum = LeadCommunicationChannelEnum::tryFrom(strtolower(trim($channel)));
        if ($channelEnum === null || ! in_array($channelEnum, self::CHANNELS, true)) {
            return $this->invalidArgs('channel must be sms, email or whatsapp.');
        }

        $instructions = Str::trimToNull($prompt);
        if ($instructions === null) {
            return $this->invalidArgs('Say what the follow-up should say: the prompt is empty.');
        }

        if (mb_strlen($instructions) > ManualFollowUpPlan::MAX_PROMPT_LENGTH) {
            return $this->invalidArgs(sprintf('The prompt is too long: keep it under %d characters.', ManualFollowUpPlan::MAX_PROMPT_LENGTH));
        }

        $startAt = $this->parseStartAt($start_at);
        if (is_array($startAt)) {
            return $startAt;
        }

        $actor = $this->actingHuman() ?? $this->user;
        $plan = new ManualFollowUpPlan(
            channel: $channelEnum->value,
            body: null,
            intervalMinutes: max(1, $every_hours ?? 24) * 60,
            maxAttempts: min(max(1, $max_attempts ?? 7), ManualFollowUpPlan::MAX_ATTEMPTS_CAP),
            startAt: $startAt,
            setAt: Carbon::now(),
            setByUsersId: $actor->getId(),
            stopOnReply: $stop_on_reply ?? true,
            prompt: $instructions,
        );

        return $this->changeLeads(
            leadId: $lead_id,
            leadIds: $lead_ids,
            confirmationToken: $confirmation_token,
            action: sprintf(
                'set its follow-up plan (%s every %d hours, up to %d messages%s%s)',
                $plan->channel,
                intdiv($plan->intervalMinutes, 60),
                $plan->maxAttempts,
                Str::trimToNull($start_at) !== null ? ', starting ' . trim($start_at) : '',
                $plan->stopOnReply ? '' : ', also after the customer replies',
            ),
            planEffect: 'replaced',
            refuse: fn (Lead $lead): ?array => $this->planRefusal($lead, $plan),
            change: fn (Lead $lead): array => $this->savePlan($lead, $plan, $actor),
        );
    }

    protected function leadChangeWarning(Lead $lead): ?string
    {
        return new LeadFollowUpEligibilityService()->aiFollowUpDisabled($lead)
            ? 'its automatic follow-up is off and will be switched on'
            : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function planRefusal(Lead $lead, ManualFollowUpPlan $plan): ?array
    {
        $eligibility = new LeadFollowUpEligibilityService();
        $pausedReason = $eligibility->pausedReason($lead);
        if ($pausedReason !== null) {
            return $this->denied(
                $pausedReason === 'ai_mode_manual'
                    ? 'A person picked an AI mode other than Full On for this lead, so follow-ups are paused on it.'
                    : 'AI is switched off for this lead, so nothing automated messages this customer.',
                ['lead_id' => $lead->getId(), 'reason' => $pausedReason],
                guidance: 'Tell the person: switch the lead to Full On and ask again, or send the first message themselves.',
            );
        }

        if (! $lead->hasOpenLeadStatus()) {
            return $this->denied(
                'This lead is closed; follow-ups only run on open leads.',
                ['lead_id' => $lead->getId(), 'reason' => 'lead_not_active'],
            );
        }

        if ($eligibility->isHandedOff($lead)) {
            return $this->denied(
                'This lead was handed off to a person, so automatic follow-ups do not run on it.',
                ['lead_id' => $lead->getId(), 'reason' => 'handed_off'],
                guidance: 'Tell the person a teammate has this customer and should write to them directly.',
            );
        }

        $peopleAiState = $lead->peopleAiState();
        if ($peopleAiState !== null && $peopleAiState->currentLeadId !== $lead->getId()) {
            return $this->denied(
                'Follow-up runs on the customer\'s current lead only, and this is not it.',
                ['lead_id' => $lead->getId(), 'current_lead_id' => $peopleAiState->currentLeadId, 'reason' => 'not_current_lead'],
                guidance: 'Offer to set the plan on the customer\'s current lead.',
            );
        }

        try {
            Agent::getByNameFromCompanyApp(LeadFollowUpJob::agentNameFor($lead), $this->company, $this->app);
        } catch (ModelNotFoundException) {
            return $this->failed('No follow-up agent is set up for this company, so the engine cannot send on its behalf.');
        }

        if (new LeadOutboundChannelResolver()->resolve($lead, FollowUpConfig::fromPlan($plan)) === []) {
            return $this->denied(
                sprintf('The lead has no usable %s contact, or has opted out of being contacted.', $plan->channel),
                ['lead_id' => $lead->getId(), 'reason' => 'no_reachable_channel'],
                guidance: 'Offer another channel the lead has, or that the person adds the contact first.',
            );
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function savePlan(Lead $lead, ManualFollowUpPlan $plan, Users $actor): array
    {
        $followUpOff = new LeadFollowUpEligibilityService()->aiFollowUpDisabled($lead);
        $replaced = $lead->getFollowUpPlan() !== null;

        new SetLeadFollowUpPlanAction($lead, $plan, $actor)->execute();

        return $this->ok(
            [
                'lead_id' => $lead->getId(),
                'channel' => $plan->channel,
                'prompt' => $plan->prompt,
                'every_hours' => intdiv($plan->intervalMinutes, 60),
                'max_attempts' => $plan->maxAttempts,
                'start_at_local' => $plan->startAt
                    ->copy()
                    ->setTimezone($this->company->getTimezoneOrUtc())
                    ->format('Y-m-d H:i'),
                'stop_on_reply' => $plan->stopOnReply,
                'replaced_active_plan' => $replaced,
                'follow_up_turned_on' => $followUpOff,
                'first_sms_carries_opt_out_notice' => $plan->channel === LeadCommunicationChannelEnum::SMS->value,
            ],
            guidance: 'Confirm to the person: the channel, what the messages will say, that the follow-up agent writes '
                . 'each one from their instructions, the cadence, the attempt cap, the start, '
                . ($plan->stopOnReply ? 'and that it stops when the lead replies. ' : 'and that it continues even if the lead replies. ')
                . 'They can cancel the plan by asking you, or pause it by switching follow-up off on the lead.',
        );
    }

    /**
     * @return Carbon|array<string, mixed>
     */
    private function parseStartAt(?string $startAt): Carbon|array
    {
        $startAt = Str::trimToNull($startAt);
        if ($startAt === null) {
            return Carbon::now();
        }

        try {
            return Carbon::parse($startAt, $this->company->getTimezoneOrUtc())->utc();
        } catch (Throwable) {
            return $this->invalidArgs('start_at must be "YYYY-MM-DD HH:MM" in the company\'s local time.');
        }
    }
}
