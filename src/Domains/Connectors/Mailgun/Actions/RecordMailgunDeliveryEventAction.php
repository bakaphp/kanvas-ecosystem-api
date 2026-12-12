<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Actions;

use Baka\Contracts\AppInterface;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Connectors\Mailgun\Enums\DeliveryStatusEnum;
use Kanvas\Connectors\Mailgun\Services\MailgunEngagementPayloadService;

/**
 * A Mailgun delivery event (accepted, delivered, failed, complained, unsubscribed, clicked) for an
 * outbound email.
 *
 * The event is matched by its Message-Id to the delivery filed at send time, and the tenant comes
 * from that delivery, not the receiver: one sending domain can serve several companies, and Mailgun
 * calls a single webhook URL per domain. An event for mail we have no delivery for (sent by another
 * system, or before this existed) is ignored rather than guessed onto a tenant.
 */
final class RecordMailgunDeliveryEventAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly MailgunEngagementPayloadService $payload
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $event = DeliveryStatusEnum::fromEvent($this->payload->event(), $this->payload->severity());

        if ($event === null) {
            return ['message' => 'Event ' . ($this->payload->event() ?: 'without a name') . ' is not a delivery event, ignored'];
        }

        $delivery = RecordEmailEventOnDeliveryAction::findDelivery($this->app, $this->payload);

        if (! $delivery instanceof Delivery) {
            return [
                'message' => 'No outbound email on record for this Message-Id, ignored',
                'message_id' => FileEmailDeliveryAction::normalizeMessageId($this->payload->messageId()),
            ];
        }

        if (! new RecordEmailEventOnDeliveryAction($delivery, $event, $this->payload)->execute()) {
            return ['message' => 'Mailgun event already recorded', 'delivery_id' => $delivery->getId()];
        }

        new ApplyEmailEventToRecipientAction($delivery, $event, $this->payload)->execute();

        return [
            'message' => 'Mailgun delivery event recorded',
            'status' => $delivery->status->value,
            'event' => $event->value,
            'delivery_id' => $delivery->getId(),
            'message_id' => $delivery->message_id,
        ];
    }
}
