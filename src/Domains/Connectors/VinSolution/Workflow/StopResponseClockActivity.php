<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\StopResponseClockAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Workflow\Concerns\LogsCallOnVinSolutionsLead;
use Kanvas\Guild\Leads\Contracts\StopsResponseClock;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;

#[WorkflowAction(
    name: 'VinSolution Stop Response Clock',
    description: 'Logs our first message to a lead, from the AI or a person, on its VinSolutions record as an outbound call '
        . 'marked not contacted, which stops VinSolutions\' response-time clock. Needs the company\'s '
        . 'VinSolutions browser session; a lead with no VinSolutions lead id is skipped '
        . '(runs on lead-first-answered, whose agent_id or user_id is named in the note; optional param note '
        . 'replaces that note)',
    integration: IntegrationsEnum::VIN_SOLUTION,
)]
class StopResponseClockActivity extends KanvasActivity implements StopsResponseClock
{
    use LogsCallOnVinSolutionsLead;

    #[Override]
    public static function crmLeadField(): string
    {
        return CustomFieldEnum::LEADS->value;
    }

    #[Override]
    public static function clockStoppedField(): string
    {
        return CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value;
    }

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
                    answeredBy: FirstAnswer::fromParams($params)->answeredBy($lead),
                    note: Str::trimmedStringOrNull($params['note'] ?? null)
                )->execute(),
            ]
        );
    }
}
