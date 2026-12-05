<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\BoostedCrm\Actions\SendLeadToBoostedCrmAction;
use Kanvas\Connectors\BoostedCrm\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;

/**
 * Only a lead whose form sent `send_to_boosted_crm` is forwarded, so the rule can run on every new
 * lead of the company while each form decides for itself. A lead is sent once.
 */
#[WorkflowAction(
    name: 'Boosted CRM Send Lead',
    description: 'Sends the lead\'s form submission to the Boosted CRM webhook, which files it in the client\'s '
        . 'Zoho. Outbound only, and once per lead. Skips any lead whose form did not send '
        . 'send_to_boosted_crm. Only useful if this company has the Boosted CRM integration.',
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
            integrationOperation: function (Lead $lead) {
                if (! filter_var($lead->get(CustomFieldEnum::SEND_TO_BOOSTED_CRM->value), FILTER_VALIDATE_BOOL)) {
                    return [
                        'message' => 'Lead form did not ask to be sent to Boosted CRM, skipping',
                        'lead_id' => $lead->getId(),
                    ];
                }

                $sentAt = $lead->get(CustomFieldEnum::SENT_AT->value);

                if ($sentAt !== null) {
                    return [
                        'message' => 'Lead was already sent to Boosted CRM on ' . (string) $sentAt,
                        'lead_id' => $lead->getId(),
                    ];
                }

                return [
                    'message' => 'Lead sent to Boosted CRM',
                    'lead_id' => $lead->getId(),
                    ...new SendLeadToBoostedCrmAction($lead)->execute(),
                ];
            },
            company: $lead->company,
        );
    }
}
