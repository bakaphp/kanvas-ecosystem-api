<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tracking\Actions;

use Kanvas\Souk\Orders\Activities\NotifyDeliveryOrderStatusActivity;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingEventAction;
use Kanvas\Souk\Shipping\Details\Actions\ResolveOrderShippingDetailAction;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Tracking\DataTransferObject\TrackingEvent;
use Throwable;

class RecordTrackingEventsAction
{
    public function __construct(protected Order $order, protected string $provider, protected array $events)
    {
    }

    public function execute(): void
    {
        try {
            $detail = new ResolveOrderShippingDetailAction($this->order, $this->provider)->execute();
            $this->fillTracking($detail);

            $timeline = collect($this->events)
                ->sortBy(fn (TrackingEvent $event): int => $event->occurredAt->getTimestamp());

            foreach ($timeline as $event) {
                new RecordShippingEventAction(
                    detail: $detail,
                    status: $event->status,
                    rawCode: $event->rawCode,
                    description: $event->description,
                    location: $event->location,
                    occurredAt: $event->occurredAt,
                )->execute();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function fillTracking(OrderShippingDetail $detail): void
    {
        if ($detail->tracking_number !== null) {
            return;
        }

        $detail->tracking_number = $this->order->tracking_client_id;
        $detail->tracking_url ??= $this->order->get(NotifyDeliveryOrderStatusActivity::TRACKING_URL_FIELD);
        $detail->save();
    }
}
