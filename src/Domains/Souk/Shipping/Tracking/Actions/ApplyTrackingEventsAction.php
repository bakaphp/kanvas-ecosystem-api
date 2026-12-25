<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tracking\Actions;

use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Tracking\DataTransferObject\TrackingEvent;
use Throwable;

class ApplyTrackingEventsAction
{
    public function __construct(protected Order $order, protected string $provider, protected array $events)
    {
    }

    public function execute(): ?TrackingEvent
    {
        new RecordTrackingEventsAction($this->order, $this->provider, $this->events)->execute();

        $latest = collect($this->events)
            ->sortBy(fn (TrackingEvent $event): int => $event->occurredAt->getTimestamp())
            ->last();

        if ($latest?->orderStatus === null) {
            return null;
        }

        try {
            $this->order->transitionToStatus($this->order->company->user, $latest->orderStatus->value);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $latest;
    }
}
