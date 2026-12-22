<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Enums;

use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;

enum DhlTrackingEventEnum: string
{
    case PICKED_UP = 'PU';
    case PROCESSED = 'PL';
    case DEPARTED_FACILITY = 'DF';
    case ARRIVED_FACILITY = 'AR';
    case WITH_DELIVERY_COURIER = 'WC';
    case DELIVERED = 'OK';
    case RETURNED_TO_SHIPPER = 'RT';
    case DELIVERY_REFUSED = 'RD';
    case NOT_HOME = 'NH';

    public function orderStatus(): ?DeliveryOrderStatusEnum
    {
        return match ($this) {
            self::DELIVERED => DeliveryOrderStatusEnum::DELIVERED,
            self::RETURNED_TO_SHIPPER, self::DELIVERY_REFUSED => DeliveryOrderStatusEnum::RETURNED,
            default => null,
        };
    }

    public function shippingStatus(): ShippingStatusEnum
    {
        return match ($this) {
            self::PICKED_UP,
            self::PROCESSED,
            self::DEPARTED_FACILITY,
            self::ARRIVED_FACILITY => ShippingStatusEnum::IN_TRANSIT,
            self::WITH_DELIVERY_COURIER => ShippingStatusEnum::OUT_FOR_DELIVERY,
            self::DELIVERED => ShippingStatusEnum::DELIVERED,
            self::RETURNED_TO_SHIPPER, self::DELIVERY_REFUSED => ShippingStatusEnum::RETURNED,
            self::NOT_HOME => ShippingStatusEnum::EXCEPTION,
        };
    }
}
