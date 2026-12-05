<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\BoostedCrm\Actions\SendLeadToBoostedCrmAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;

#[WorkflowAction(
    name: 'Boosted CRM Send Lead',
    description: 'Sends the lead\'s form submission to the Boosted CRM webhook, which files it in the client\'s '
        . 'Zoho. Outbound only. Which leads are sent is the rule\'s condition. Only useful if this company '
        . 'has the Boosted CRM integration.',
    integration: IntegrationsEnum::BOOSTED_CRM,
)]
class SendLeadToBoostedCrmActivity extends KanvasActivity implements WorkflowActivityInterface
{
    public $tries = 3;

    /**
     * @param Lead $lead
     */
    #[Override]
    public function execute(Model $lead, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $lead,
            app: $app,
            integration: IntegrationsEnum::BOOSTED_CRM,
            additionalParams: $params,
            integrationOperation: fn (Lead $lead) => [
                'message' => 'Lead sent to Boosted CRM',
                'lead_id' => $lead->getId(),
                ...new SendLeadToBoostedCrmAction($lead)->execute(),
            ],
            company: $lead->company,
        );
    }
}
