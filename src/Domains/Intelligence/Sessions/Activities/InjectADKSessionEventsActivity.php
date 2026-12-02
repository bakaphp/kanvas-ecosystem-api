<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Sessions\Activities;

use Kanvas\Apps\Models\Apps;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\KanvasActivity;

/**
 * The Google ADK service it fed is retired. Rules of existing companies still name this step, so the
 * class stays and does nothing rather than every one of those rules being edited.
 *
 * @todo v2: delete with the rule steps and the `actions` row that name it.
 */
#[WorkflowAction(
    name: 'Inject ADK Session Events',
    description: 'Retired: does nothing. Kept only so rules that already name it keep running; do not wire it.',
)]
class InjectADKSessionEventsActivity extends KanvasActivity
{
    public function execute(Channel $channel, Apps $app, array $params): array
    {
        return [];
    }
}
