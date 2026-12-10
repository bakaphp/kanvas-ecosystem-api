<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\StopResponseClockAction;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

/**
 * The call is logged through the dealer's CarDashboard browser session, which most dealers never
 * stored: that is a skip. A lead missing its VinSolutions ids or a session that died is a FAILED
 * run for someone to fix, not a Sentry report.
 */
#[WorkflowAction(
    name: 'VinSolution Stop Response Clock',
    description: 'Logs the agent\'s first message to a lead on its VinSolutions record as an outbound call '
        . 'marked not contacted, which stops VinSolutions\' response-time clock. Needs the company\'s '
        . 'VinSolutions browser session; a lead that did not come from VinSolutions is skipped '
        . '(runs on agent-reached-out, whose agent_id names the agent in the note; optional param note '
        . 'replaces that note)',
    integration: IntegrationsEnum::VIN_SOLUTION,
)]
class StopResponseClockActivity extends KanvasActivity
{
    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Lead || ! $entity->get('downloaded_from_vin_solution')) {
            return $this->skipWorkflow('Not a lead VinSolutions is timing; nothing to stop');
        }

        if (empty($entity->company->get(ConfigurationEnum::SESSION_COOKIES->value))) {
            return $this->skipWorkflow('Company has no VinSolutions browser session to log the call with');
        }

        return $this->executeIntegration(
            entity: $entity,
            app: $app,
            integration: IntegrationsEnum::VIN_SOLUTION,
            additionalParams: $params,
            integrationOperation: function () use ($entity, $params): array {
                try {
                    $stoppedAt = new StopResponseClockAction(
                        lead: $entity,
                        agent: AgentReachOutAction::agentWhoReachedOut($entity, $params),
                        note: Str::trimmedStringOrNull($params['note'] ?? null)
                    )->execute();
                } catch (ValidationException $e) {
                    return $this->failWorkflow([
                        'message' => $e->getMessage(),
                        'lead_id' => $entity->getId(),
                    ]);
                }

                return [
                    'message' => 'VinSolutions response clock stopped',
                    'lead_id' => $entity->getId(),
                    'stopped_at' => $stoppedAt,
                ];
            },
            company: $entity->company,
        );
    }
}
