<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Activities;

use Kanvas\Connectors\Domex\Booking\DomexShippingCarrier;
use Kanvas\Souk\Shipping\Booking\Activities\FlagCancelledShipmentActivity;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Override;

#[WorkflowAction(
    name: 'Domex Flag Cancelled Shipment',
    description: 'Flags a cancelled order whose Domex guide was already created for manual review and emails the owner, '
        . 'until annulling through the API is confirmed; staff annul the guide in Enviamex. Does nothing for an order that was never booked.',
    integration: IntegrationsEnum::DOMEX,
)]
class FlagCancelledDomexShipmentActivity extends FlagCancelledShipmentActivity
{
    #[Override]
    protected function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::DOMEX;
    }

    #[Override]
    protected function carrier(): ShippingCarrier
    {
        return new DomexShippingCarrier();
    }
}
