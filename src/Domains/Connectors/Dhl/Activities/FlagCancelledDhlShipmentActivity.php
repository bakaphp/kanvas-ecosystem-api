<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Activities;

use Kanvas\Connectors\Dhl\Booking\DhlShippingCarrier;
use Kanvas\Souk\Shipping\Booking\Activities\FlagCancelledShipmentActivity;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Override;

#[WorkflowAction(
    name: 'DHL Flag Cancelled Shipment',
    description: 'Flags a cancelled order whose DHL shipment was already booked for manual review and emails the owner, '
        . 'since DHL cannot void a booking and staff must cancel the pickup in MyDHL. Does nothing for an order that was never booked.',
    integration: IntegrationsEnum::DHL,
)]
class FlagCancelledDhlShipmentActivity extends FlagCancelledShipmentActivity
{
    #[Override]
    protected function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::DHL;
    }

    #[Override]
    protected function carrier(): ShippingCarrier
    {
        return new DhlShippingCarrier();
    }
}
