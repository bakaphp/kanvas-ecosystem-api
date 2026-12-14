<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Activities;

use Baka\Contracts\AppInterface;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\SaveLeadLinkedFieldsAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'Generate Lead Linked Field',
    description: 'Fills a lead field that is derived from other fields, keeping computed values current.',
)]
class GenerateLeadLinkedFieldActivity extends KanvasActivity
{
    public function execute(Lead $lead, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $lead,
            app: $app,
            integration: IntegrationsEnum::INTERNAL,
            integrationOperation: fn () => new SaveLeadLinkedFieldsAction($lead)->execute(),
            additionalParams: $params,
            company: $lead->company,
        );
    }
}
