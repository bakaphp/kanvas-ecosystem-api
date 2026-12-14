<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Actions\PushNoteAction;
use Kanvas\Connectors\HubSpot\Activities\Concerns\RunsHubSpotOperation;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\KanvasActivity;
use Override;

#[WorkflowAction(
    name: 'HubSpot Push Lead Note',
    description: 'Copies a public note written on a lead to HubSpot, as a note on the lead\'s deal and its person\'s '
        . 'contact. AI-assist, internal, summary and control messages never leave Kanvas. Created on the company '
        . 'when HubSpot is connected.',
    integration: IntegrationsEnum::HUBSPOT,
)]
final class PushNoteActivity extends KanvasActivity implements WorkflowActivityInterface
{
    use RunsHubSpotOperation;

    #[Override]
    public function execute(Model $message, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        if (! $message instanceof Message) {
            return $this->skipWorkflow('Not a message.');
        }

        $lead = $message->entity(Lead::class);

        if (! $lead instanceof Lead
            || $message->messageType?->verb !== LeadMessageTypeEnum::NOTES->value
            || ! $message->isPublic()
            || $message->isLocked()) {
            return $this->skipWorkflow('Not a public note on a lead.');
        }

        return $this->executeIntegration(
            entity: $message,
            app: $app,
            integration: IntegrationsEnum::HUBSPOT,
            additionalParams: $params,
            integrationOperation: fn (
                Message $message,
                AppInterface $app,
                IntegrationsCompany $integrationCompany
            ): array => $this->runHubSpot(
                fn (): array => new PushNoteAction($message, $lead, $integrationCompany)->execute()
            ),
            company: $message->company,
        );
    }
}
