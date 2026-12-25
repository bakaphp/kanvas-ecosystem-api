<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Activities;

use Kanvas\Connectors\Dhl\Booking\DhlShippingCarrier;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Activities\BookShipmentActivity;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Override;

#[WorkflowAction(
    name: 'DHL Create Shipment',
    description: 'Books a DHL Express shipment for a DHL order that reached ready-for-dispatch: replays the applied quote, '
        . 'stores the tracking number, tracking link and label on the order, and moves it to dispatched; the customer email comes from the delivery order status notice.',
    integration: IntegrationsEnum::DHL,
)]
class CreateDhlShipmentActivity extends BookShipmentActivity
{
    #[Override]
    protected function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::DHL;
    }

    #[Override]
    protected function carrier(Order $order): ShippingCarrier
    {
        return new DhlShippingCarrier();
    }
}
