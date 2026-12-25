<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Activities;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Elead\Actions\AddOutBoundPhoneCallActivityToLeadAction;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Contracts\StopsResponseClock;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;

/**
 * Elead times how long a dealer takes to answer a new opportunity. Our first message is
 * that answer, so it is logged on the opportunity as a completed phone call, which is what stops
 * the clock.
 */
#[WorkflowAction(
    name: 'Elead Stop Response Clock',
    description: 'Logs our first message to a lead, from the AI or a person, on its Elead opportunity as a completed phone call, '
        . 'which stops Elead\'s response-time clock. A lead that did not come from Elead is skipped '
        . '(runs on lead-first-answered, params message_id, agent_id, user_id)',
    integration: IntegrationsEnum::ELEAD,
)]
class StopResponseClockActivity extends KanvasActivity implements StopsResponseClock
{
    #[Override]
    public static function crmLeadField(): string
    {
        return CustomFieldEnum::OPPORTUNITY_ID->value;
    }

    #[Override]
    public static function clockStoppedField(): string
    {
        return CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value;
    }

    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        $answer = FirstAnswer::fromParams($params);

        if (! $entity instanceof Lead || $answer->messageId === 0 || ! $entity->get('downloaded_from_eleads')) {
            return $this->skipWorkflow('Not a lead Elead is timing; nothing to stop');
        }

        if (empty($entity->get(CustomFieldEnum::OPPORTUNITY_ID->value))) {
            return $this->failWorkflow([
                'message' => 'Lead has no Elead opportunity to log the answer on',
                'lead_id' => $entity->getId(),
            ]);
        }

        return $this->executeIntegration(
            entity: $entity,
            app: $app,
            integration: IntegrationsEnum::ELEAD,
            additionalParams: $params,
            integrationOperation: function () use ($entity, $answer): array {
                $answeredBy = $answer->answeredBy($entity);

                return [
                    'message' => 'Elead response clock stopped',
                    'lead_id' => $entity->getId(),
                    'activity_id' => new AddOutBoundPhoneCallActivityToLeadAction($entity)
                        ->execute($answeredBy . ' Takes Over', $answeredBy . ' stops the clock'),
                ];
            },
            company: $entity->company,
        );
    }
}
