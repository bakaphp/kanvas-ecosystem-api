<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Activities;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\SaveLeadLinkedFieldsAction;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\UpdatePersonFromLinkedFieldsAction;
use Kanvas\Connectors\SalesAssist\LinkedFields\LinkedFieldsSource;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'Sales Assist Apply PDF Editor Fields',
    description: 'When staff save the e-sign PDF editor (the lead\'s actions_pdf_custom_form custom field), '
        . 'copies the buyer\'s name, phone, email and address to the person and rebuilds the linked fields',
)]
class ApplyLeadLinkedFieldsActivity extends KanvasActivity
{
    public $tries = 3;

    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Lead) {
            return $this->skipWorkflow('Not a lead');
        }

        $fields = LinkedFieldsSource::editorFields($entity);

        if ($fields === []) {
            return $this->skipWorkflow('The lead has no PDF editor fields');
        }

        if ($entity->people !== null) {
            new UpdatePersonFromLinkedFieldsAction($entity->people, $fields)->execute();
        }

        return new SaveLeadLinkedFieldsAction($entity)->execute();
    }
}
