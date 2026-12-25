<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\Actions;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Souk\Orders\Activities\NotifyDeliveryOrderStatusActivity;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\BookedShipment;
use Kanvas\Souk\Shipping\Booking\Enums\BookingStateEnum;
use Kanvas\Souk\Shipping\Booking\Exceptions\ShippingBookingException;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingBookingAction;
use Kanvas\Souk\Shipping\Details\Actions\ResolveOrderShippingDetailAction;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Throwable;

class BookShipmentAction
{
    public const int LOCK_SECONDS = 300;

    public function __construct(protected ShippingCarrier $carrier, protected Order $order)
    {
    }

    public static function lockKey(ShippingCarrier $carrier, Order $order): string
    {
        return $carrier->provider() . '-booking:' . $order->uuid;
    }

    public static function lock(ShippingCarrier $carrier, Order $order): Lock
    {
        return Cache::lock(self::lockKey($carrier, $order), self::LOCK_SECONDS);
    }

    public function execute(): array
    {
        $shipping = (array) ($this->order->metadata['shipping'] ?? []);

        if (($shipping[ShippingConditionEnum::PROVIDER->value] ?? null) !== $this->carrier->provider()) {
            return $this->skipped("The order was not quoted with {$this->carrier->provider()}");
        }

        $lock = self::lock($this->carrier, $this->order);

        if (! $lock->get()) {
            return $this->skipped('Another booking of this order is running');
        }

        try {
            return $this->bookOnce();
        } finally {
            $lock->release();
        }
    }

    private function bookOnce(): array
    {
        $state = $this->bookingState();

        if ($state === BookingStateEnum::PENDING && empty($this->order->tracking_client_id)) {
            return $this->complete($this->lookup() ?? throw $this->carrier->exceptionClass()::pendingWithoutTracking());
        }

        if ($state !== null) {
            return $this->skipped("Booking state is already {$state->value}");
        }

        if ($this->order->orderStatus()->value('slug') !== DeliveryOrderStatusEnum::READY_FOR_DISPATCH->value) {
            return $this->skipped('The order is no longer ready for dispatch');
        }

        $prepared = $this->carrier->prepare($this->order);

        $this->reserve();

        return $this->complete($this->book($prepared));
    }

    private function book(array $prepared): BookedShipment
    {
        try {
            return $this->carrier->book($this->order, $prepared);
        } catch (ShippingBookingException $exception) {
            if (! $exception->mayExistAtCarrier()) {
                $this->release();
            }

            throw $exception;
        } catch (Throwable $exception) {
            return $this->lookup() ?? throw $exception;
        }
    }

    private function lookup(): ?BookedShipment
    {
        try {
            return $this->carrier->lookup($this->order);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function reserve(): void
    {
        $this->order->set($this->carrier->bookingStateField(), BookingStateEnum::PENDING->value);
        $this->moveDetail(ShippingStatusEnum::PENDING, ShippingStatusEnum::BOOKING);
    }

    private function release(): void
    {
        $this->order->del($this->carrier->bookingStateField());
        $this->moveDetail(ShippingStatusEnum::BOOKING, ShippingStatusEnum::PENDING);
    }

    private function complete(BookedShipment $shipment): array
    {
        $this->order->tracking_client_id = $shipment->trackingNumber;
        $this->order->shipped_date = Carbon::now()->toDateTimeString();
        $this->order->saveQuietly();

        $this->carrier->afterBooked($this->order, $shipment);
        $this->order->set($this->carrier->bookingStateField(), BookingStateEnum::BOOKED->value);

        $this->recordShippingBooking($shipment);
        $this->attachDocuments($shipment);
        $this->order->set(NotifyDeliveryOrderStatusActivity::TRACKING_URL_FIELD, $shipment->trackingUrl);
        $this->order->transitionToStatus($this->order->company->user, DeliveryOrderStatusEnum::DISPATCHED->value);

        return [
            'order' => $this->order->getId(),
            'status' => 'success',
            'tracking_number' => $shipment->trackingNumber,
        ];
    }

    private function recordShippingBooking(BookedShipment $shipment): void
    {
        try {
            new RecordShippingBookingAction(
                detail: $this->detail(),
                trackingNumber: $shipment->trackingNumber,
                trackingUrl: $shipment->trackingUrl,
                carrierCharge: $shipment->carrierCharge,
            )->execute();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function attachDocuments(BookedShipment $shipment): void
    {
        foreach ($shipment->documents as $document) {
            try {
                $this->carrier->attachDocument($this->order, $document);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function moveDetail(ShippingStatusEnum $from, ShippingStatusEnum $to): void
    {
        try {
            $detail = $this->detail();

            if ($detail->status === $from) {
                $detail->status = $to;
                $detail->save();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function detail(): OrderShippingDetail
    {
        return new ResolveOrderShippingDetailAction(
            $this->order,
            $this->carrier->provider(),
            $this->order->metadata['shipping'][ShippingConditionEnum::SERVICE->value] ?? null
        )->execute();
    }

    private function bookingState(): ?BookingStateEnum
    {
        $state = $this->order->get($this->carrier->bookingStateField());

        return $state === null ? null : BookingStateEnum::tryFrom((string) $state);
    }

    private function skipped(string $reason): array
    {
        return ['order' => $this->order->getId(), 'status' => 'skipped', 'message' => $reason];
    }
}
