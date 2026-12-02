<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Webhooks;

use Illuminate\Http\Request;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotEventAction;
use Kanvas\Connectors\HubSpot\Services\HubSpotSignatureService;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;

#[WorkflowAction(
    name: 'HubSpot CRM Webhook',
    description: 'Receives signed HubSpot contact and note events and syncs them to Kanvas CRM.',
)]
final class ProcessHubSpotWebhookJob extends ProcessWebhookJob
{
    #[Override]
    public static function authenticateRequest(Request $request, ReceiverWebhook $receiver): bool
    {
        return HubSpotSignatureService::isValidRequest($request, $receiver);
    }

    public function execute(): array
    {
        $events = $this->webhookRequest->payload;
        if (! is_array($events) || ! array_is_list($events)) {
            return ['message' => 'HubSpot payload must be an event list'];
        }

        $processed = 0;
        foreach ($events as $event) {
            if (is_array($event)) {
                (new SyncHubSpotEventAction($this->receiver, $event))->execute();
                $processed++;
            }
        }

        return ['message' => 'HubSpot events processed', 'count' => $processed];
    }
}
