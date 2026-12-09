<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Telnyx\Actions;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Messages\Actions\RecordDeliveryEventAction;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Connectors\Telnyx\StatusMap;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * A Telnyx `message.sent` / `message.finalized` event on the ledger. The event's own `occurred_at`
 * is part of what makes it one event, so Telnyx retrying the same webhook is recorded once.
 */
final class RecordMessageStatusAction
{
    /** @var array<string, mixed> */
    private readonly array $message;

    /**
     * @param array<string, mixed> $event the webhook's `data`: `event_type`, `occurred_at`, `payload`
     */
    public function __construct(
        private readonly ReceiverWebhook $receiver,
        private readonly array $event
    ) {
        $this->message = (array) ($event['payload'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $id = trim((string) ($this->message['id'] ?? ''));
        $status = strtolower(trim((string) ($this->message['to'][0]['status'] ?? '')));

        if ($id === '' || $status === '') {
            return ['status' => 422, 'message' => 'The message id and its recipient status are required'];
        }

        $delivery = Delivery::query()
            ->fromApp($this->receiver->app)
            ->fromCompany((int) $this->receiver->companies_id)
            ->reportedBy(TelnyxHandler::slug(), $id)
            ->first();

        if (! $delivery instanceof Delivery) {
            return ['message' => 'No outbound text on record for this Telnyx message, ignored', 'id' => $id];
        }

        $deliveryStatus = StatusMap::toDeliveryStatus($status);
        $error = $this->message['errors'][0] ?? null;

        $recorded = $deliveryStatus !== null && new RecordDeliveryEventAction(
            delivery: $delivery,
            status: $deliveryStatus,
            providerStatus: $status,
            payload: $this->message,
            occurredAt: isset($this->event['occurred_at']) ? Carbon::parse((string) $this->event['occurred_at']) : null,
            errorCode: Str::trimToNull(isset($error['code']) ? (string) $error['code'] : null),
            error: Str::trimToNull($error['detail'] ?? $error['title'] ?? null)
        )->execute();

        return [
            'message' => $recorded
                ? 'Telnyx status recorded on delivery'
                : 'Telnyx status already recorded on delivery',
            'id' => $id,
            'telnyx_status' => $status,
            'delivery_id' => $delivery->getId(),
        ];
    }
}
