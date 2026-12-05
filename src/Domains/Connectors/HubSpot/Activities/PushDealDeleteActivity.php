<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Actions\QueueHubSpotArchiveAction;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\KanvasActivity;
use Override;

/**
 * Runs synchronously on the delete, while the lead still carries its HubSpot link (the delete wipes
 * the lead's custom fields right after).
 */
#[WorkflowAction(
    name: 'HubSpot Delete Deal',
    description: 'When a lead is deleted in Kanvas, deletes its HubSpot deal (HubSpot keeps it in its recycle bin '
        . 'for 90 days). Created on the company when HubSpot is connected.',
    integration: IntegrationsEnum::HUBSPOT,
)]
final class PushDealDeleteActivity extends KanvasActivity implements WorkflowActivityInterface
{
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
                Model $lead,
                AppInterface $app,
                IntegrationsCompany $integrationCompany
            ): array => new QueueHubSpotArchiveAction(
                $lead,
                $integrationCompany,
                CustomFieldEnum::DEAL_ID,
                'deals'
            )->execute(),
            company: $lead->company,
        );
    }
}
