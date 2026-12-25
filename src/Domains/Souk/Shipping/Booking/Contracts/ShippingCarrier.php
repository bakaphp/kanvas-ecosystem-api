<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\Contracts;

use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\BookedShipment;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\ShipmentDocument;

interface ShippingCarrier
{
    public function provider(): string;

    public function bookingStateField(): string;

    public function exceptionClass(): string;

    public function prepare(Order $order): array;

    public function book(Order $order, array $prepared): BookedShipment;

    public function lookup(Order $order): ?BookedShipment;

    public function attachDocument(Order $order, ShipmentDocument $document): void;

    public function afterBooked(Order $order, BookedShipment $shipment): void;
}
