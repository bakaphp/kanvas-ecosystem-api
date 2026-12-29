<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\FollowUp;

use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ChangesLeads;
use Kanvas\Intelligence\FollowUp\Actions\EndLeadFollowUpPlanAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Cancel Lead Follow-up Plan', category: 'crm')]
class CancelLeadFollowUpPlanTool extends Tool implements RequiresSystemAgent
{
    use ChangesLeads;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'cancel_lead_follow_up_plan';

    protected ?string $description = 'Stop the follow-up plan a person set on one or several leads with set_lead_follow_up_plan. The stage\'s '
        . 'automatic follow-up applies again afterwards; to silence that too, use set_lead_follow_up_enabled.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            ...$this->leadProperties(),
            $this->confirmationTokenProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?int $lead_id = null,
        ?string $lead_ids = null,
        ?string $confirmation_token = null,
    ): array {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('follow-up plan');
        }

        return $this->changeLeads(
            leadId: $lead_id,
            leadIds: $lead_ids,
            confirmationToken: $confirmation_token,
            action: 'cancel its follow-up plan',
            planEffect: 'cancelled',
            refuse: fn (Lead $lead): ?array => $lead->getFollowUpPlan() === null ? $this->nothingToCancel($lead) : null,
            change: $this->cancelPlan(...),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function cancelPlan(Lead $lead): array
    {
        $attemptsSent = $lead->getFollowUpStateCount();
        $plan = new EndLeadFollowUpPlanAction($lead, ManualFollowUpPlan::REASON_CANCELLED)->execute();
        if ($plan === null) {
            return $this->nothingToCancel($lead);
        }

        return $this->ok([
            'lead_id' => $lead->getId(),
            'channel' => $plan->channel,
            'attempts_sent' => $attemptsSent,
            'max_attempts' => $plan->maxAttempts,
        ], guidance: 'The plan is cancelled; the stage follow-up applies again.');
    }

    /**
     * @return array<string, mixed>
     */
    private function nothingToCancel(Lead $lead): array
    {
        return $this->noop(['lead_id' => $lead->getId()], guidance: 'No follow-up plan is running on this lead.');
    }
}
