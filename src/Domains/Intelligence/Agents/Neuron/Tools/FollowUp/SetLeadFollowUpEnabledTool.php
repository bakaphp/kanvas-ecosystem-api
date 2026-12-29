<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp;

use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ChangesLeads;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpPlanService;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * The same switch as the follow-up toggle in the lead view. Off silences the stage follow-up and
 * pauses any plan on the lead; on resumes both. It does not cancel a plan: that is
 * cancel_lead_follow_up_plan.
 */
#[AgentTool(name: 'Set Lead Follow-up Enabled', category: 'crm')]
class SetLeadFollowUpEnabledTool extends Tool implements RequiresSystemAgent
{
    use ChangesLeads;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'set_lead_follow_up_enabled';

    protected ?string $description = 'Switch automatic follow-up on or off for one or several leads, the same switch as the toggle in the '
        . 'lead view. Off stops the stage follow-up and pauses any follow-up plan on the lead; on resumes them. '
        . 'Use it when a person says "stop following up with this lead" or "turn follow-up back on". It is also how a person '
        . 'answers the question asked when their follow-up plan sent all its messages: true when they want the regular '
        . 'follow-up to continue, false when they want it to stay off.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            ...$this->leadProperties(),
            new ToolProperty(
                name: 'enabled',
                type: PropertyType::BOOLEAN,
                description: 'true to switch follow-up on, false to switch it off.',
                required: true,
            ),
            $this->confirmationTokenProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        bool $enabled,
        ?int $lead_id = null,
        ?string $lead_ids = null,
        ?string $confirmation_token = null,
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('follow-up switch');
        }

        $eligibility = new LeadFollowUpEligibilityService();

        return $this->changeLeads(
            leadId: $lead_id,
            leadIds: $lead_ids,
            confirmationToken: $confirmation_token,
            action: $enabled ? 'switch its follow-up on' : 'switch its follow-up off',
            planEffect: $enabled ? null : 'paused',
            // A plan already paused by the switch has nothing left to ask about.
            refuse: fn (Lead $lead): ?array => ! $enabled
                && $lead->getFollowUpPlan() !== null
                && $eligibility->aiFollowUpDisabled($lead)
                    ? $this->alreadySwitched($lead, $enabled)
                    : null,
            change: fn (Lead $lead): array => $this->switchFollowUp($lead, $enabled),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function alreadySwitched(Lead $lead, bool $enabled, bool $awaitedApproval = false): array
    {
        return $this->noop($this->switchPayload($lead, $enabled), guidance: match (true) {
            $awaitedApproval => 'Follow-up was already on for this lead; the person\'s yes is recorded.',
            $enabled => 'Follow-up was already on for this lead.',
            default => 'Follow-up was already off for this lead.',
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function switchPayload(Lead $lead, bool $enabled): array
    {
        return [
            'lead_id' => $lead->getId(),
            'enabled' => $enabled,
            'plan_active' => $lead->getFollowUpPlan() !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function switchFollowUp(Lead $lead, bool $enabled): array
    {
        $payload = $this->switchPayload($lead, $enabled);
        $actorId = ($this->actingHuman() ?? $this->user)->getId();
        $plans = new LeadFollowUpPlanService();

        if (! $enabled && $plans->declineStageFollowUp($lead, $actorId)) {
            return $this->ok(
                [...$payload, 'stage_follow_up_approval' => LeadFollowUpPlanService::APPROVAL_DECLINED],
                guidance: 'Recorded: the regular follow-up stays off for this lead and the person will not be asked again. '
                    . 'It can be switched back on at any time.'
            );
        }

        $eligibility = new LeadFollowUpEligibilityService();
        $awaitedApproval = $enabled && $plans->approveStageFollowUp($lead, $actorId);

        $currentlyEnabled = ! $eligibility->aiFollowUpDisabled($lead);
        if ($currentlyEnabled === $enabled) {
            return $this->alreadySwitched($lead, $enabled, $awaitedApproval);
        }

        $trigger = $enabled ? TriggersEnum::FOLLOW_UP_ON : TriggersEnum::FOLLOW_UP_OFF;
        new ApplyAiModeAction($lead, $trigger->value)->execute();
        $lead->emitLedgerEvent('lead.follow_up.toggled', payload: [
            'stage_id' => $lead->pipeline_stage_id,
            'enabled' => $enabled,
            'by_users_id' => $actorId,
            'approved_stage_follow_up' => $awaitedApproval,
        ]);

        if ($awaitedApproval) {
            // On is not the same as sending: a plan can run on a stage with no follow-up of its own,
            // and switching follow-up on does not lift a hand-picked Support or Off.
            $lead->refresh();
            $blockedBy = $eligibility->skipReason($lead, $eligibility->configFor($lead)) ?? $eligibility->pausedReason($lead);

            return $this->ok(
                [
                    ...$payload,
                    'stage_follow_up_approval' => LeadFollowUpPlanService::APPROVAL_APPROVED,
                    'regular_follow_up_blocked_by' => $blockedBy,
                ],
                guidance: $blockedBy === null
                    ? 'Approved: follow-up is on again and the regular follow-up applies to this lead from its current stage.'
                    : sprintf(
                        'Approved and follow-up is on again, but the regular follow-up will not send for this lead yet (%s). '
                        . 'Tell the person that, do not promise a message.',
                        $blockedBy
                    )
            );
        }

        return $this->ok($payload, guidance: $enabled
            ? 'Follow-up is on again; a paused plan resumes at the next hourly pass.'
            : ($payload['plan_active']
                ? 'Follow-up is off; the plan on this lead is paused, not cancelled, and resumes if it is switched back on.'
                : 'Follow-up is off for this lead.'));
    }
}
