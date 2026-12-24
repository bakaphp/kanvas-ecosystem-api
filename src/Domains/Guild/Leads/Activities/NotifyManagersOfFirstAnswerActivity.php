<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Activities;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\DataTransferObject\FirstAnswer;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\KanvasActivity;

#[WorkflowAction(
    name: 'Leads Notify Managers Of First Answer',
    description: 'Tells the company\'s BDC managers that the AI was the first to answer a lead. Off until the '
        . 'company turns on ai_stop_the_clock_notifications_enabled; an answer a person wrote is skipped '
        . '(runs on lead-first-answered)',
)]
class NotifyManagersOfFirstAnswerActivity extends KanvasActivity
{
    // A retry after the send would tell the managers twice; retryUntil() makes the worker ignore $tries.
    public $maxExceptions = 1;

    public function execute(Model $entity, Apps $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $entity instanceof Lead) {
            return $this->skipWorkflow('Not a lead');
        }

        $result = new NotifyLeadStakeholdersService($entity)->onFirstAnswer(FirstAnswer::fromParams($params));

        return isset($result['skipped'])
            ? $this->skipWorkflow('Managers not told: ' . $result['skipped'])
            : ['message' => 'Managers told the AI answered first', ...$result];
    }
}
