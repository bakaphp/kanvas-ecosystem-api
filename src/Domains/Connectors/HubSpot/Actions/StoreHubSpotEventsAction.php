<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Illuminate\Http\Request;
use Kanvas\Connectors\HubSpot\Webhooks\HubSpotEventsWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;

/**
 * One HubSpot account's share of a delivery, stored as a call on its company's receiver and queued.
 * Stored here, not through the receiver's own URL: the signature was checked against the shared
 * endpoint, and the company's receiver accepts nothing by itself.
 */
final class StoreHubSpotEventsAction
{
    /**
     * @param list<array<string, mixed>> $events
     */
    public function __construct(
        private readonly ReceiverWebhook $receiver,
        private readonly array $events,
        private readonly Request $request,
    ) {
    }

    public function execute(): ReceiverWebhookCall
    {
        $call = ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $this->receiver->getId(),
            'url' => $this->request->fullUrl(),
            'headers' => $this->request->headers->all(),
            'payload' => [HubSpotEventsWebhookJob::PAYLOAD_KEY => $this->events],
            'raw_payload' => json_encode($this->events),
        ]);

        dispatch(new HubSpotEventsWebhookJob($call));

        return $call;
    }
}
