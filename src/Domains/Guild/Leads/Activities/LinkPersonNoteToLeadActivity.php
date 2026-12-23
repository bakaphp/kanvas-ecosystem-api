<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Activities;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\KanvasActivity;

/**
 * Steps of one rule run in weight order, separate rules do not: this only helps a CRM push that comes
 * after it in the same rule.
 */
#[WorkflowAction(
    name: 'Link Person Note To Lead',
    description: 'Links a note written on a person to the lead being worked for them, because a CRM files notes '
        . 'on leads only. Runs on the message created event, as the first step of the rule that pushes notes '
        . 'to the CRM: give it a lower weight than the push. Sends nothing.',
)]
class LinkPersonNoteToLeadActivity extends KanvasActivity
{
    public $tries = 3;

    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Message || $entity->messageType?->verb !== LeadMessageTypeEnum::NOTES->value) {
            return $this->skipWorkflow('Not a note');
        }

        if ($entity->entity(Lead::class) !== null) {
            return $this->skipWorkflow('The note is already linked to a lead');
        }

        $people = $entity->entity(People::class);

        // createMessage takes the person's id as sent, so the app and the company are checked here.
        if (
            ! $people instanceof People
            || (int) $people->apps_id !== (int) $entity->apps_id
            || (int) $people->companies_id !== (int) $entity->companies_id
        ) {
            return $this->skipWorkflow('Not a note on a person of this app and company');
        }

        // Never a closed lead: a push to it can change its status.
        $lead = LeadsRepository::getPeopleNewestOpenLead($people);

        if ($lead === null) {
            return $this->skipWorkflow('The person has no open lead');
        }

        $entity->addEntity($lead);

        return [
            'message' => 'Note linked to the lead',
            'message_id' => $entity->getId(),
            'lead_id' => $lead->getId(),
        ];
    }
}
