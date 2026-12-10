<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\PushLinkedFieldsVehiclesAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'VinSolution Push PDF Editor Vehicles',
    description: 'When staff save the e-sign PDF editor (the lead\'s actions_pdf_custom_form custom field), '
        . 'updates the lead\'s vehicle of interest and trade-in on VinSolutions with the corrected values',
    integration: IntegrationsEnum::VIN_SOLUTION,
)]
class PushLinkedFieldsVehiclesActivity extends KanvasActivity
{
    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Lead || empty($entity->get(CustomFieldEnum::LEADS->value))) {
            return $this->skipWorkflow('Not a VinSolutions lead');
        }

        return $this->executeIntegration(
            entity: $entity,
            app: $app,
            integration: IntegrationsEnum::VIN_SOLUTION,
            additionalParams: $params,
            integrationOperation: function () use ($entity): array {
                try {
                    $result = new PushLinkedFieldsVehiclesAction($entity)->execute();
                } catch (VinSolutionException $e) {
                    return $this->failWorkflow([
                        'message' => $e->getMessage(),
                        'lead_id' => $entity->getId(),
                    ]);
                }

                return [
                    'message' => 'PDF editor vehicles sent to VinSolutions',
                    'lead_id' => $entity->getId(),
                    ...$result,
                ];
            },
            company: $entity->company,
        );
    }
}
