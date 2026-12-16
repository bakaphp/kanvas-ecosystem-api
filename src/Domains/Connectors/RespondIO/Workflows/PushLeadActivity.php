<?php

declare(strict_types=1);

namespace Kanvas\Connectors\RespondIO\Workflows;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\RespondIO\Actions\PushLeadAction;
use Kanvas\Connectors\RespondIO\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'RespondIO Push Lead',
    description: 'Pushes the lead into Respond.io so the CRM has it: the contact, its tags, the lead\'s '
        . 'description and notes as comments, an open conversation and a lifecycle stage ("New Lead" unless '
        . 'the lifecycle_stage param names another, and only for a contact with none). Outbound one-way sync — it '
        . 'writes to Respond.io and does not bring anything back, and it does not contact the customer. Only '
        . 'useful if this company actually runs Respond.io; several connectors ship a near-identical '
        . 'step, so pick the one matching the CRM the company uses.',
    integration: IntegrationsEnum::RESPOND_IO,
)]
class PushLeadActivity extends KanvasActivity
{
    public $tries = 3;

    public function execute(Lead $lead, Apps $app, array $params): array
    {
        $company = $lead->company;

        $bearerToken = $company->get(ConfigurationEnum::BEARER_TOKEN->value)
            ?? $app->get(ConfigurationEnum::BEARER_TOKEN->value);

        if (! $bearerToken) {
            return [
                'error' => 'Respond.io bearer token not configured for this company or app',
            ];
        }

        return $this->executeIntegration(
            entity: $lead,
            app: $app,
            integration: IntegrationsEnum::RESPOND_IO,
            additionalParams: $params,
            integrationOperation: function (Lead $lead) use ($params): array {
                $response = new PushLeadAction(
                    lead: $lead,
                    lifecycleStage: Str::trimToNull((string) ($params['lifecycle_stage'] ?? ''))
                )->execute();

                return [
                    'message' => $response['follow_up'] === 'deferred'
                        ? 'Respond.io is still creating this contact; the push is finished in a few minutes'
                        : 'Lead pushed to Respond.io successfully',
                    'contact' => $response,
                ];
            },
            company: $company,
        );
    }
}
