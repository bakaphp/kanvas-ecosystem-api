<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ConfirmsLeadOutsideConversation;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsLeadOwnerForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\FollowUp\Actions\SetLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpConfig;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\Jobs\LeadFollowUpJob;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\FollowUp\Services\LeadOutboundChannelResolver;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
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
    use ConfirmsLeadOutsideConversation;
    use GuardsLeadOwnerForTool;
    use ReportsToolOutcome;
    use ResolvesLeadForTool;
    use TrackByInputs;

    private const array CHANNELS = [
        LeadCommunicationChannelEnum::SMS,
        LeadCommunicationChannelEnum::EMAIL,
        LeadCommunicationChannelEnum::WHATSAPP,
    ];

    protected string $name = 'set_lead_follow_up_plan';

    protected ?string $description = 'Set up a custom follow-up for a lead on the person\'s behalf: one channel, every N hours, up to '
        . 'a number of attempts, stopping as soon as the lead replies. You pass a prompt, not a finished text: the '
        . 'follow-up agent writes each message from it and from the conversation so far, under the company\'s own '
        . 'follow-up rules. Use it whenever someone asks for several messages to a lead over time: "follow up with '
        . 'this lead for 7 days", "run a 3-day email campaign on this lead", "text them daily until they answer". '
        . 'Never schedule those as tasks for yourself. It is also how to send ONE message to a lead later ("text her '
        . 'at noon", "email him tomorrow at 9"): max_attempts=1 with start_at; it goes out on the first hourly pass at or after start_at. '
        . 'Any lead owner can use it, no administrator needed. It replaces the stage\'s automatic follow-up for '
        . 'that lead while it runs. Once it has sent all its messages, follow-up is switched off for the lead and the person '
        . 'is asked whether the regular follow-up should continue. If the result says the lead\'s follow-up is switched off, tell the person and '
        . 'call again with confirm_enable_follow_up=true once they agree to switch it back on.'
        . ' When the lead belongs to another customer than this conversation, the first call only answers confirmation_required: nothing is done until the person agrees in a new message and you call again with the confirmation_token.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The lead to follow up with (from search_leads or the lead in context).',
                required: true,
            ),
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
            new ToolProperty(
                name: 'confirm_enable_follow_up',
                type: PropertyType::BOOLEAN,
                description: 'Pass true only after the person agreed to switch the lead\'s follow-up back on.',
                required: false,
            ),
            $this->confirmationTokenProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $lead_id,
        string $channel,
        string $prompt,
        ?int $every_hours = null,
        ?int $max_attempts = null,
        ?string $start_at = null,
        ?bool $stop_on_reply = null,
        ?bool $confirm_enable_follow_up = null,
        ?string $confirmation_token = null,
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('follow-up plan');
        }

        $lead = $this->resolveLeadOrError($lead_id);
        if (is_array($lead)) {
            return $lead;
        }

        $refusal = $this->requireLeadOwnerOrAdminOrError($lead, 'set its follow-up');
        if ($refusal !== null) {
            return $refusal;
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

        $eligibility = new LeadFollowUpEligibilityService();
        $pausedReason = $eligibility->pausedReason($lead);
        if ($pausedReason !== null) {
            return $this->denied(
                $pausedReason === 'ai_mode_manual'
                    ? 'This lead is in manual AI mode, so nothing automated messages this customer.'
                    : 'AI is switched off for this lead, so nothing automated messages this customer.',
                ['lead_id' => $lead->getId(), 'reason' => $pausedReason],
                guidance: 'Tell the person: switch AI on for the lead and ask again, or send the first message themselves.',
            );
        }

        if (! $lead->hasOpenLeadStatus()) {
            return $this->denied(
                'This lead is closed; follow-ups only run on open leads.',
                ['lead_id' => $lead->getId(), 'reason' => 'lead_not_active'],
            );
        }

        try {
            Agent::getByNameFromCompanyApp(LeadFollowUpJob::agentNameFor($lead), $this->company, $this->app);
        } catch (ModelNotFoundException) {
            return $this->failed('No follow-up agent is set up for this company, so the engine cannot send on its behalf.');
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

        if (new LeadOutboundChannelResolver()->resolve($lead, FollowUpConfig::fromPlan($plan)) === []) {
            return $this->denied(
                sprintf('The lead has no usable %s contact, or has opted out of being contacted.', $channelEnum->value),
                ['lead_id' => $lead->getId(), 'reason' => 'no_reachable_channel'],
                guidance: 'Offer another channel the lead has, or that the person adds the contact first.',
            );
        }

        $followUpOff = $eligibility->aiFollowUpDisabled($lead);
        if ($followUpOff && ! $confirm_enable_follow_up) {
            return $this->noop(
                ['lead_id' => $lead->getId(), 'needs_confirmation' => true, 'reason' => 'lead_follow_up_disabled'],
                guidance: 'Automatic follow-up is switched off on this lead. Ask the person: to run their plan it will '
                    . 'be switched back on, and their plan replaces the stage default for this lead while it runs. '
                    . 'Nothing was set yet; call again with confirm_enable_follow_up=true once they agree.',
            );
        }

        // Last, so the person's one-use yes is not spent on a call another check then turns down.
        $unconfirmed = $this->confirmLeadOutsideConversation($lead, $confirmation_token, 'set its follow-up plan');
        if ($unconfirmed !== null) {
            return $unconfirmed;
        }

        try {
            new SetLeadFollowUpPlanAction($lead, $plan, $actor)->execute();
        } catch (Throwable $e) {
            report($e);

            return $this->failed('The plan could not be saved: ' . $e->getMessage());
        }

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
