<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Dhl\Client;
use Kanvas\Connectors\Dhl\Enums\BookingStateEnum;
use Kanvas\Connectors\Dhl\Enums\CustomFieldEnum;
use Kanvas\Connectors\Dhl\Enums\DhlTrackingEventEnum;
use Kanvas\Connectors\Dhl\Providers\DhlShippingProvider;
use Kanvas\Souk\Orders\Activities\NotifyDeliveryOrderStatusActivity;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingEventAction;
use Kanvas\Souk\Shipping\Details\Actions\ResolveOrderShippingDetailAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Throwable;

class SyncDhlTrackingAction
{
    public const int NUMBERS_PER_CALL = 200;
    public const int STALE_AFTER_DAYS = 30;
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

        $dispatched = $this->ordersIn(DeliveryOrderStatusEnum::DISPATCHED)
            ->reject(fn (Order $order): bool => $order->get(CustomFieldEnum::BOOKING_STATE->value) === BookingStateEnum::MANUAL_REVIEW->value);

        foreach ($dispatched->chunk(self::NUMBERS_PER_CALL) as $chunk) {
            $this->syncChunk($chunk->keyBy('tracking_client_id'), $summary);
        }

        foreach ($this->finishedWithPendingShipping() as $order) {
            $this->recordShippingEvents($order, $this->storedEvents($order));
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

            $this->recordShippingEvents($order, $shipment['events'] ?? []);

            try {
                $summary['transitioned'] += (int) $this->applyLatestEvent($order, $shipment['events'] ?? []);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function recordShippingEvents(Order $order, array $events): void
    {
        try {
            $detail = new ResolveOrderShippingDetailAction($order, DhlShippingProvider::NAME)->execute();

            if ($detail->tracking_number === null) {
                $detail->tracking_number = $order->tracking_client_id;
                $detail->tracking_url ??= $order->get(NotifyDeliveryOrderStatusActivity::TRACKING_URL_FIELD);
                $detail->save();
            }

            $dated = collect($events)
                ->filter(fn (array $event): bool => ! empty($event['date']))
                ->sortBy(fn (array $event): string => $this->occurredAt($event)->toIso8601String());

            foreach ($dated as $event) {
                new RecordShippingEventAction(
                    detail: $detail,
                    status: $this->shippingStatusOf($event),
                    rawCode: (string) ($event['typeCode'] ?? ''),
                    description: Str::trimToNull($event['description'] ?? null),
                    location: Str::trimToNull($event['serviceArea'][0]['description'] ?? null),
                    occurredAt: $this->occurredAt($event),
                )->execute();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function occurredAt(array $event): Carbon
    {
        $moment = ($event['date'] ?? '') . ' ' . ($event['time'] ?? '') . ' ' . ($event['GMTOffset'] ?? '');

        return Carbon::parse(trim($moment))->utc();
    }

    private function applyLatestEvent(Order $order, array $events): bool
    {
        $latest = collect($events)->sortBy(fn (array $event): string => ($event['date'] ?? '') . ' ' . ($event['time'] ?? ''))->last();
        $status = DhlTrackingEventEnum::tryFrom((string) ($latest['typeCode'] ?? ''))?->orderStatus();

        if ($status === null) {
            return false;
        }

        $order->transitionToStatus($this->company->user, $status->value);

        if ($status !== DeliveryOrderStatusEnum::DELIVERED) {
            return true;
        }

        $order->set(CustomFieldEnum::DELIVERED_AT->value, ($latest['date'] ?? '') . ' ' . ($latest['time'] ?? ''));

        $this->storeEpod($order);

        return true;
    }

    private function storeEpod(Order $order): bool
    {
        $this->epodAttempted[$order->getId()] = true;
        $proof = new Client($this->company)->proofOfDelivery((string) $order->tracking_client_id);
        $document = $proof['documents'][0] ?? null;

        if ($document === null) {
            return false;
        }

        app(AttachDhlDocumentAction::class)->execute(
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
                fn (array $event): bool => $this->shippingStatusOf($event)?->isFinal() === true
            ));
    }

    private function storedEvents(Order $order): array
    {
        $shipment = Str::jsonToArray($order->get(CustomFieldEnum::TRACKING->value));

        return is_array($shipment) ? ($shipment['events'] ?? []) : [];
    }

    private function shippingStatusOf(array $event): ?ShippingStatusEnum
    {
        return DhlTrackingEventEnum::tryFrom((string) ($event['typeCode'] ?? ''))?->shippingStatus();
    }

    private function deliveredWithoutEpod(): Collection
    {
        return $this->ordersIn(DeliveryOrderStatusEnum::DELIVERED)
            ->filter(fn (Order $order): bool => ! isset($this->epodAttempted[$order->getId()])
                && $order->get(CustomFieldEnum::EPOD_STORED_AT->value) === null);
    }

    private function ordersIn(DeliveryOrderStatusEnum $status): Collection
    {
        $orderStatus = $status->forApp($this->app);

        if ($orderStatus === null) {
            return new Collection();
        }

        return Order::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->where('order_status_id', $orderStatus->getId())
            ->whereNotNull('tracking_client_id')
            ->where('shipped_date', '>=', Carbon::now()->subDays(self::STALE_AFTER_DAYS))
            ->get();
    }
}
