<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\StopResponseClockAction;
use Kanvas\Connectors\VinSolution\Workflow\Concerns\LogsCallOnVinSolutionsLead;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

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
    use LogsCallOnVinSolutionsLead;

    public function execute(Model $entity, Apps $app, array $params): array
    {
        return $this->logCallOnVinSolutionsLead(
            $entity,
            $app,
            $params,
            fn (Lead $lead): array => [
                'message' => 'VinSolutions response clock stopped',
                'stopped_at' => new StopResponseClockAction(
                    lead: $lead,
                    agent: AgentReachOutAction::agentWhoReachedOut($lead, $params),
                    note: Str::trimmedStringOrNull($params['note'] ?? null)
                )->execute(),
            ]
        );
    }
}
