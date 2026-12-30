<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Activities;

use Kanvas\Connectors\Domex\Booking\DomexShippingCarrier;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Activities\BookShipmentActivity;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Override;

#[WorkflowAction(
    name: 'Domex Create Shipment',
    description: 'Creates the Domex guide for a Domex order that reached ready-for-dispatch, attaches the label, '
        . 'stores the guide on the order and moves it to dispatched; invoicing and the pickup request stay in Enviamex.',
    integration: IntegrationsEnum::DOMEX,
)]
class CreateDomexShipmentActivity extends BookShipmentActivity
{
    #[Override]
    protected function integration(): IntegrationsEnum
    {
        return IntegrationsEnum::DOMEX;
    }

    #[Override]
    protected function carrier(Order $order): ShippingCarrier
    {
        return new DomexShippingCarrier();
    }
}
