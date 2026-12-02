<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Activities;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

/**
 * Workflow-engine adapter for the outbound-first reach-out flow. Fires on
 * WorkflowEnum::CREATED + system_module=Lead. All logic lives in
 * AgentReachOutAction so it's testable without workflow-engine internals.
 */
#[WorkflowAction(
    name: 'Agent Reach Out To Lead',
    description: 'Has the agent reach out to a lead on its preferred channel. This CONTACTS the customer. '
        . 'Approval mode, if the company has it on, holds the message for a human first.',
)]
class AgentReachOutActivity extends KanvasActivity
{
    public $tries = 3;

    /**
     * Typed Model, not Lead: the queued path fills a missing class-typed argument from the container,
     * so a rule on another entity would arrive with an empty Lead in front and every argument shifted.
     */
    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Lead) {
            return $this->skipWorkflow('Not a lead');
        }

        $lead = $entity;

        return $this->executeIntegration(
            entity: $lead,
            app: $app,
            integration: IntegrationsEnum::INTERNAL,
            additionalParams: $params,
            integrationOperation: function () use ($lead, $app, $params): array {
                $this->validateBeforeReachOut($lead, $app, $params);

                $result = new AgentReachOutAction(
                    $lead,
                    $params,
                    deferDelivery: $this->shouldDeferDelivery($lead),
                )->execute();
                $this->afterReachOut($lead, $app, $params, $result);
                $status = AgentReachOutAction::workflowStatusOf($result);

                if ($status !== null) {
                    $this->setWorkflowStatus($status);
                }

                return $result;
            },
            company: $lead->company,
            throwException: $this->shouldThrowIntegrationException(),
        );
    }

    protected function validateBeforeReachOut(Lead $lead, Apps $app, array $params): void
    {
    }

    protected function shouldDeferDelivery(Lead $lead): ?bool
    {
        return null; // Preserve the generic action's support-mode policy.
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function afterReachOut(Lead $lead, Apps $app, array $params, array $result): void
    {
    }

    protected function shouldThrowIntegrationException(): bool
    {
        return false;
    }
}
