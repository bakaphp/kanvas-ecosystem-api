<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\LogCallOnLeadAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\CustomerContactedEnum;
use Kanvas\Connectors\VinSolution\Workflow\Concerns\LogsCallOnVinSolutionsLead;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'VinSolution Log Customer Responded',
    description: 'Logs the customer\'s first reply on a lead as a call marked contacted on its VinSolutions '
        . 'record, with the note "Customer responded via SalesAssist." Needs the company\'s VinSolutions '
        . 'browser session; a lead that did not come from VinSolutions is skipped (runs on '
        . 'customer-responded; optional param note replaces the note)',
    integration: IntegrationsEnum::VIN_SOLUTION,
)]
class LogCustomerRespondedActivity extends KanvasActivity
{
    use LogsCallOnVinSolutionsLead;

    public const string DEFAULT_NOTE = 'Customer responded via SalesAssist.';

    public function execute(Model $entity, Apps $app, array $params): array
    {
        return $this->logCallOnVinSolutionsLead(
            $entity,
            $app,
            $params,
            fn (Lead $lead): array => [
                'message' => 'VinSolutions customer response logged',
                'logged_at' => new LogCallOnLeadAction(
                    lead: $lead,
                    contacted: CustomerContactedEnum::YES,
                    note: Str::trimmedStringOrNull($params['note'] ?? null) ?? self::DEFAULT_NOTE,
                    loggedAtField: CustomFieldEnum::CUSTOMER_RESPONSE_LOGGED_AT,
                )->execute(),
            ]
        );
    }
}
