<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tracking\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Spatie\LaravelData\Data;

class TrackingEvent extends Data
{
    public function __construct(
        public readonly string $rawCode,
        public readonly Carbon $occurredAt,
        public readonly ?ShippingStatusEnum $status = null,
        public readonly ?DeliveryOrderStatusEnum $orderStatus = null,
        public readonly ?string $description = null,
        public readonly ?string $location = null,
    ) {
    }
}
