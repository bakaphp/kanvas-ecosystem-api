<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Actions\PushLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;

#[WorkflowAction(name: 'HubSpot Push Lead Note')]
final class PushLeadNoteActivity extends KanvasActivity implements WorkflowActivityInterface
{
    #[Override]
    public function execute(Model $message, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $message instanceof Message) {
            return ['message' => 'HubSpot note activity requires a Message'];
        }

        $lead = $message->entity(Lead::class);
        if (! $lead instanceof Lead) {
            return ['message' => 'Message is not attached to a lead'];
        }

        return $this->executeIntegration(
            entity: $message,
            app: $app,
            integration: IntegrationsEnum::HUBSPOT,
            additionalParams: $params,
            integrationOperation: fn () => new PushLeadNoteAction($message, $lead)->execute(),
            company: $message->company,
        );
    }
}
