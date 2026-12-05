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

#[WorkflowAction(
    name: 'HubSpot Delete Contact',
    description: 'When a person is deleted in Kanvas, deletes their HubSpot contact (HubSpot keeps it in its recycle '
        . 'bin for 90 days). Created on the company when HubSpot is connected.',
    integration: IntegrationsEnum::HUBSPOT,
)]
final class PushContactDeleteActivity extends KanvasActivity implements WorkflowActivityInterface
{
    #[Override]
    public function execute(Model $people, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $people,
            app: $app,
            integration: IntegrationsEnum::HUBSPOT,
            additionalParams: $params,
            integrationOperation: fn (
                Model $people,
                AppInterface $app,
                IntegrationsCompany $integrationCompany
            ): array => new QueueHubSpotArchiveAction(
                $people,
                $integrationCompany,
                CustomFieldEnum::CONTACT_ID,
                'contacts'
            )->execute(),
            company: $people->company,
        );
    }
}
