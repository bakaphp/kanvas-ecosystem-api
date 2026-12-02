<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsLeadOwnerForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Intelligence\Triggers\Actions\TriggerLeadIntelligenceAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * The same switch as the AI mode selector in the lead view. It gives "stop messaging this customer" a
 * reversible answer: the only other tool matching those words is mark_person_do_not_contact, which
 * opts the person out of every channel and cannot be undone from a chat.
 */
#[AgentTool(name: 'Set Lead AI Mode', category: 'crm')]
class SetLeadAiModeTool extends Tool implements RequiresSystemAgent
{
    use GuardsLeadOwnerForTool;
    use ReportsToolOutcome;
    use ResolvesLeadForTool;
    use TrackByInputs;

    protected string $name = 'set_lead_ai_mode';

    protected ?string $description = 'Set how the AI agent works one lead, the same switch as the AI mode selector '
        . 'in the lead view. "off": nothing automated messages this customer any more, no replies, no reach-outs '
        . 'and no follow-ups; teammates can still message them by hand. "support": teammates answer first and the '
        . 'agent replies only when nobody has answered the customer within the company\'s wait time. '
        . '"full_on": the agent answers the customer by itself again. '
        . 'Use "off" when a person says "stop messaging this customer" or "turn the AI off on this lead". '
        . 'This is not a do-not-contact: the customer is not opted out and a person can switch the mode back.';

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
                description: 'The lead to switch.',
                required: true,
            ),
            new ToolProperty(
                name: 'mode',
                type: PropertyType::STRING,
                description: 'One of: off, support, full_on.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $lead_id, string $mode): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('AI mode');
        }

        $trigger = match (strtolower(trim($mode))) {
            'off' => TriggersEnum::MANUAL_OFF,
            'support' => TriggersEnum::MANUAL_SUPPORT,
            'full_on' => TriggersEnum::MANUAL_FON,
            default => null,
        };
        if ($trigger === null) {
            return $this->invalidArgs('The mode must be one of: off, support, full_on.');
        }

        $lead = $this->resolveLeadOrError($lead_id);
        if (is_array($lead)) {
            return $lead;
        }

        $refusal = $this->requireLeadOwnerOrAdminOrError($lead, 'change its AI mode');
        if ($refusal !== null) {
            return $refusal;
        }

        $target = $trigger->manualMode();
        $previous = $this->pinnedMode($lead);

        if ($previous === $target) {
            return $this->noop(
                $this->payload($lead, $target),
                guidance: 'The lead was already in this mode; nothing changed.',
            );
        }

        try {
            new TriggerLeadIntelligenceAction($lead, $trigger->value)->execute();
        } catch (Throwable $e) {
            // The mode is written before the remote sessions are told; what the lead now holds decides.
            report($e);
        }

        if ($this->pinnedMode($lead) !== $target) {
            return $this->failed(
                'The AI mode could not be changed.',
                ['lead_id' => $lead->getId()],
                guidance: 'Say the mode was NOT changed and that the person can switch it in the lead view.',
            );
        }

        $lead->emitLedgerEvent('lead.ai_mode.set', payload: [
            'mode' => $target->value,
            'previous_mode' => $previous?->value,
            'by_users_id' => $this->actingHuman()?->getId(),
        ]);

        return $this->ok($this->payload($lead, $target), guidance: match ($target) {
            IntelligenceModeEnum::IDLE => 'Nothing automated messages this customer now, follow-ups included. '
                . 'Teammates can still write to them, and the mode can be switched back at any time.',
            IntelligenceModeEnum::SUPPORT => 'Teammates answer this customer first; '
                . 'the agent replies only when nobody has.',
            default => 'The agent answers this customer by itself again. '
                . 'Report follow_up_paused_reason if it is set.',
        });
    }

    /**
     * Only a mode a person picked counts as already set: an unpinned lead follows its type's default,
     * which changes with the company's working hours.
     */
    private function pinnedMode(Lead $lead): ?IntelligenceModeEnum
    {
        if (! (bool) $lead->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value)) {
            return null;
        }

        return IntelligenceModeEnum::tryFrom((string) $lead->get(ConfigurationEnum::AI_MODE->value));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Lead $lead, IntelligenceModeEnum $mode): array
    {
        $eligibility = new LeadFollowUpEligibilityService();

        return [
            'lead_id' => $lead->getId(),
            'mode' => $mode->value,
            'follow_up_enabled' => ! $eligibility->aiFollowUpDisabled($lead),
            'follow_up_paused_reason' => $eligibility->pausedReason($lead),
        ];
    }
}
