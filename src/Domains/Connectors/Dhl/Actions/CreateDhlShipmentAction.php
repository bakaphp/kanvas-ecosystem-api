<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Actions;

use Kanvas\Connectors\Dhl\Booking\DhlShippingCarrier;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Actions\BookShipmentAction;

class CreateDhlShipmentAction
{
    public function __construct(protected Order $order)
    {
    }

    public function execute(): array
    {
        return new BookShipmentAction(new DhlShippingCarrier(), $this->order)->execute();
    }
}
