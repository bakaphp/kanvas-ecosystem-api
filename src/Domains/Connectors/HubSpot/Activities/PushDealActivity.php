<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Actions\PushDealAction;
use Kanvas\Connectors\HubSpot\Activities\Concerns\RunsHubSpotOperation;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\KanvasActivity;
use Override;

#[WorkflowAction(
    name: 'HubSpot Push Deal',
    description: 'Creates or updates the HubSpot deal of a lead: name, description, pipeline and stage, owner, '
        . 'close date and lost reason, with the lead\'s person and participants as contacts. Sends only what '
        . 'changed. Created on the company when HubSpot is connected.',
    integration: IntegrationsEnum::HUBSPOT,
)]
final class PushDealActivity extends KanvasActivity implements WorkflowActivityInterface
{
    use RunsHubSpotOperation;

    #[Override]
    public function execute(Model $lead, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $lead,
            app: $app,
            integration: IntegrationsEnum::HUBSPOT,
            additionalParams: $params,
            integrationOperation: fn (
                Lead $lead,
                AppInterface $app,
                IntegrationsCompany $integrationCompany
            ): array => $this->runHubSpot(
                fn (): array => new PushDealAction($lead, $integrationCompany)->execute()
            ),
            company: $lead->company,
        );
    }
}
