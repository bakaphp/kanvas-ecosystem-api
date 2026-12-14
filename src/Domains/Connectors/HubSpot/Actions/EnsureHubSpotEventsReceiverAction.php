<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Webhooks\HubSpotEventsWebhookJob;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Actions\CreateReceiverWebhookAction;
use Kanvas\Workflow\DataTransferObject\ReceiverWebhook as ReceiverWebhookData;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;

/**
 * The company's receiver for HubSpot events. HubSpot posts every account's events to one URL
 * (HubSpotReceiverController), which stores each account's share on its company's receiver, so the
 * calls and their results show up with the company's other receivers.
 */
final class EnsureHubSpotEventsReceiverAction
{
    public function __construct(
        private readonly IntegrationsCompany $integrationCompany,
        private readonly Apps $app,
        private readonly ?Users $user = null,
    ) {
    }

    public function execute(): ReceiverWebhook
    {
        $existing = $this->find();

        if ($existing instanceof ReceiverWebhook) {
            return $existing;
        }

        $company = $this->integrationCompany->company;

        return new CreateReceiverWebhookAction(
            new ReceiverWebhookData(
                app: $this->app,
                company: $company,
                user: $this->user ?? $company->user,
                action: WorkflowAction::forClass(HubSpotEventsWebhookJob::class),
                name: 'HubSpot events · ' . $company->name,
                description: 'Contact, deal and activity changes from the company\'s HubSpot account.',
                configuration: [],
                run_async: true,
            )
        )->execute();
    }

    public function find(): ?ReceiverWebhook
    {
        return ReceiverWebhook::query()
            ->fromApp($this->app)
            ->fromCompany($this->integrationCompany->company)
            ->where('action_id', WorkflowAction::forClass(HubSpotEventsWebhookJob::class)->getId())
            ->notDeleted()
            ->first();
    }
}
