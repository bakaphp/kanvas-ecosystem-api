<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Webhooks;

use Illuminate\Http\Request;
use Kanvas\Connectors\HubSpot\Jobs\SyncHubSpotObjectJob;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotCredentials;
use Kanvas\Connectors\HubSpot\Support\HubSpotEvents;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Override;

#[WorkflowAction(
    name: 'HubSpot Events Receiver',
    description: 'Contact, deal and activity changes from a company\'s HubSpot account. Fed only by the shared '
        . 'HubSpot endpoint, which checks HubSpot\'s signature and routes each account\'s events to its company. '
        . 'Infrastructure of the HubSpot connection, not a step to attach to a record.',
    integration: IntegrationsEnum::HUBSPOT,
)]
final class HubSpotEventsWebhookJob extends ProcessWebhookJob
{
    public const string PAYLOAD_KEY = 'events';

    /**
     * Never reachable by its own URL: HubSpot signs with Kanvas's app secret against the shared
     * endpoint's URI, so a direct post to the company's receiver can't be verified.
     */
    #[Override]
    public static function authenticateRequest(Request $request, ReceiverWebhook $receiver): bool
    {
        return false;
    }

    #[Override]
    public function execute(): array
    {
        $integrationCompany = HubSpotConnections::forCompany($this->receiver->app, $this->receiver->company);

        if ($integrationCompany === null) {
            return ['message' => 'HubSpot is not connected for this company.'];
        }

        $events = (array) ($this->webhookRequest->payload[self::PAYLOAD_KEY] ?? []);
        $objects = HubSpotEvents::byObject(
            array_values(array_filter($events, 'is_array')),
            new HubSpotCredentials($this->receiver->app)->appId()
        );

        foreach ($objects as $object) {
            SyncHubSpotObjectJob::dispatch(
                $integrationCompany,
                $this->receiver->app,
                (int) ($object['events'][0]['portalId'] ?? 0),
                $object['type']->value,
                $object['id'],
                $object['events']
            );
        }

        return [
            'events' => count($events),
            'objects' => count($objects),
        ];
    }
}
