<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Activities;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Actions\CreateCrmNoteAction;
use Kanvas\Connectors\SalesAssist\Actions\CreateSocialChannelForContactAction;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'SalesAssist Create Contact Channel',
    description: 'Opens the messaging channel between an agent and a contact or lead, so there is somewhere '
        . 'for the conversation to live. Creates the channel only; it sends no message. Needs an agent, '
        . 'and does nothing without one.',
    integration: IntegrationsEnum::INTERNAL,
    params: [
        'agent_id' => 'The agent the channel belongs to, one of the company\'s own. Required — without it the '
            . 'step errors.',
        'ai_assist_agent_id' => 'Optional. Agent for the lead AI Assist channel when AI Assist is enabled; '
            . 'falls back to the company ai_assist_agent setting, then to agent_id.',
    ],
)]
class CreateSocialChannelActivity extends KanvasActivity
{
    public function execute(
        Contact|Lead $entity,
        Apps $app,
        array $params
    ): array {
        if (empty($params['agent_id'])) {
            return [
                'error' => 'Agent ID is required to create social channel',
            ];
        }

        $company = $entity instanceof Lead ? $entity->company : $entity->people->company;

        return $this->executeIntegration(
            entity: $entity,
            app: $app,
            integration: IntegrationsEnum::INTERNAL,
            integrationOperation: function () use ($entity, $app, $company, $params): array {
                if (! $this->isCompanyAgent((int) $params['agent_id'], $app, $company)) {
                    return $this->failWorkflow([
                        'message' => 'Agent ' . $params['agent_id'] . ' is not an agent of this company',
                        'entity' => null,
                    ]);
                }

                if ($entity instanceof Lead) {
                    return $this->executeForLead($entity, $app, $params);
                }

                return $this->executeForContact($entity, $app, $params);
            },
            company: $company
        );
    }

    /**
     * The id can come from a client. By id: given the models, an app key widens the scope to every
     * company. An inactive agent still counts, it keeps the company's conversations.
     */
    private function isCompanyAgent(int $agentId, Apps $app, Companies $company): bool
    {
        return Agent::query()
            ->whereKey($agentId)
            ->fromApp($app->getId())
            ->fromCompany($company->getId())
            ->notDeleted()
            ->exists();
    }

    private function executeForLead(Lead $lead, Apps $app, array $params): array
    {
        $results = [];
        $people = $lead->people;

        if (! $people instanceof People) {
            return [
                'error' => 'No people associated with this lead',
            ];
        }

        $contacts = $people->contacts;

        if ($contacts->isEmpty()) {
            return [
                'error' => 'No contacts found for this lead',
            ];
        }

        $hasNewChannel = false;
        foreach ($contacts as $contact) {
            $result = new CreateSocialChannelForContactAction(
                $contact,
                $app,
                $params,
                $lead
            )->execute();
            $results[] = $result;

            if (! empty($result['is_new_channel'])) {
                $hasNewChannel = true;
            }
        }

        CreateAIAssistChannelAction::ifEnabled(
            $lead,
            $app,
            $params,
            (int) $params['agent_id']
        )?->execute();

        $crmNoteResult = $hasNewChannel
            ? new CreateCrmNoteAction($lead, $app)->execute()
            : null;

        return [
            'success' => true,
            'results' => $results,
            'crm_note' => $crmNoteResult,
        ];
    }

    private function executeForContact(
        Contact $contact,
        Apps $app,
        array $params,
        ?Lead $leadOverride = null
    ): array {
        return new CreateSocialChannelForContactAction(
            $contact,
            $app,
            $params,
            $leadOverride
        )->execute();
    }
}
