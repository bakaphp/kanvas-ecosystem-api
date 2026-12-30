<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Dhl\Booking\DhlShippingCarrier;
use Kanvas\Connectors\Dhl\Client;
use Kanvas\Connectors\Dhl\Enums\CustomFieldEnum;
use Kanvas\Connectors\Dhl\Enums\DhlTrackingEventEnum;
use Kanvas\Connectors\Dhl\Providers\DhlShippingProvider;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\AttachShipmentDocumentAction;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Tracking\Actions\ApplyTrackingEventsAction;
use Kanvas\Souk\Shipping\Tracking\Actions\FindTrackableOrdersAction;
use Kanvas\Souk\Shipping\Tracking\Actions\RecordTrackingEventsAction;
use Kanvas\Souk\Shipping\Tracking\DataTransferObject\TrackingEvent;
use Throwable;

class SyncDhlTrackingAction
{
    public const int NUMBERS_PER_CALL = 200;
    public const int STALE_AFTER_DAYS = FindTrackableOrdersAction::STALE_AFTER_DAYS;
    public const string EPOD_FIELD = 'dhl-epod';

    private array $epodAttempted = [];

    public function __construct(
        protected AppInterface $app,
        protected Companies $company,
    ) {
    }

    public function execute(): array
    {
        $summary = ['polled' => 0, 'transitioned' => 0, 'epod_stored' => 0];

        $dispatched = $this->ordersIn(DeliveryOrderStatusEnum::DISPATCHED);

        foreach ($dispatched->chunk(self::NUMBERS_PER_CALL) as $chunk) {
            $this->syncChunk($chunk->keyBy('tracking_client_id'), $summary);
        }

        foreach ($this->finishedWithPendingShipping() as $order) {
            new RecordTrackingEventsAction($order, DhlShippingProvider::NAME, $this->storedEvents($order))->execute();
        }

        foreach ($this->deliveredWithoutEpod() as $order) {
            $summary['epod_stored'] += (int) $this->storeEpod($order);
        }

        return $summary;
    }

    private function syncChunk(Collection $ordersByAwb, array &$summary): void
    {
        $response = new Client($this->company)->tracking($ordersByAwb->keys()->all());

        foreach ($response['shipments'] ?? [] as $shipment) {
            $order = $ordersByAwb->get($shipment['shipmentTrackingNumber'] ?? null);

            if ($order === null) {
                continue;
            }

            $summary['polled']++;
            $order->set(CustomFieldEnum::TRACKING->value, $shipment);
            $order->set(CustomFieldEnum::TRACKING_UPDATED_AT->value, Carbon::now()->toIso8601String());

            try {
                $events = $shipment['events'] ?? [];
                $timeline = $this->trackingEvents($events);
                $moved = new ApplyTrackingEventsAction($order, DhlShippingProvider::NAME, $timeline)->execute();
                $summary['transitioned'] += (int) ($moved !== null);

                if ($moved?->orderStatus === DeliveryOrderStatusEnum::DELIVERED) {
                    $this->markDelivered($order, $events);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function trackingEvents(array $events): array
    {
        return collect($events)
            ->filter(fn (array $event): bool => ! empty($event['date']))
            ->map(function (array $event): TrackingEvent {
                $code = DhlTrackingEventEnum::tryFrom((string) ($event['typeCode'] ?? ''));

                return new TrackingEvent(
                    rawCode: (string) ($event['typeCode'] ?? ''),
                    occurredAt: $this->occurredAt($event),
                    status: $code?->shippingStatus(),
                    orderStatus: $code?->orderStatus(),
                    description: Str::trimToNull($event['description'] ?? null),
                    location: Str::trimToNull($event['serviceArea'][0]['description'] ?? null),
                );
            })
            ->values()
            ->all();
    }

    private function occurredAt(array $event): Carbon
    {
        $moment = ($event['date'] ?? '') . ' ' . ($event['time'] ?? '') . ' ' . ($event['GMTOffset'] ?? '');

        return Carbon::parse(trim($moment))->utc();
    }

    private function markDelivered(Order $order, array $events): void
    {
        $latest = collect($events)->sortBy(fn (array $event): string => ($event['date'] ?? '') . ' ' . ($event['time'] ?? ''))->last();
        $order->set(CustomFieldEnum::DELIVERED_AT->value, ($latest['date'] ?? '') . ' ' . ($latest['time'] ?? ''));

        $this->storeEpod($order);
    }

    private function storeEpod(Order $order): bool
    {
        $this->epodAttempted[$order->getId()] = true;
        $proof = new Client($this->company)->proofOfDelivery((string) $order->tracking_client_id);
        $document = $proof['documents'][0] ?? null;

        if ($document === null) {
            return false;
        }

        app(AttachShipmentDocumentAction::class)->execute(
            $order,
            $document['content'],
            "dhl-epod-{$order->tracking_client_id}.pdf",
            self::EPOD_FIELD
        );
        $order->set(CustomFieldEnum::EPOD_STORED_AT->value, Carbon::now()->toIso8601String());

        return true;
    }

    private function finishedWithPendingShipping(): Collection
    {
        $finished = [
            ...$this->ordersIn(DeliveryOrderStatusEnum::DELIVERED),
            ...$this->ordersIn(DeliveryOrderStatusEnum::RETURNED),
        ];

        return EloquentCollection::make($finished)
            ->load('shippingDetails.events')
            ->reject(fn (Order $order): bool => $order->shippingDetails->contains(
                fn (OrderShippingDetail $detail): bool => $detail->wasClosedByCarrier()
            ))
            ->filter(fn (Order $order): bool => collect($this->storedEvents($order))->contains(
                fn (TrackingEvent $event): bool => $event->status?->isFinal() === true
            ));
    }

    private function storedEvents(Order $order): array
    {
        $shipment = Str::jsonToArray($order->get(CustomFieldEnum::TRACKING->value));

        return is_array($shipment)
            ? rescue(fn (): array => $this->trackingEvents($shipment['events'] ?? []), [])
            : [];
    }

    private function deliveredWithoutEpod(): Collection
    {
        return $this->ordersIn(DeliveryOrderStatusEnum::DELIVERED)
            ->filter(fn (Order $order): bool => ! isset($this->epodAttempted[$order->getId()])
                && $order->get(CustomFieldEnum::EPOD_STORED_AT->value) === null);
    }

    private function ordersIn(DeliveryOrderStatusEnum $status): Collection
    {
        return new FindTrackableOrdersAction(
            app: $this->app,
            company: $this->company,
            carrier: new DhlShippingCarrier(),
            includeUnquoted: true,
        )->execute($status);
    }
}
