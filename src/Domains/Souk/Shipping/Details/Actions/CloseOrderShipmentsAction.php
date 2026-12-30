<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;

class CloseOrderShipmentsAction
{
    public const string RAW_CODE = 'order';

    public function __construct(
        protected Order $order,
        protected ShippingStatusEnum $status,
        protected Carbon $closedAt,
    ) {
    }

    public function execute(): void
    {
        foreach ($this->order->shippingDetails()->get() as $detail) {
            new RecordShippingEventAction(
                detail: $detail,
                status: $this->status,
                rawCode: self::RAW_CODE,
                description: 'Order marked as ' . $this->status->value,
                location: null,
                occurredAt: $this->closedAt,
                fromCarrier: false,
            )->execute();
        }
    }
}
