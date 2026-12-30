<?php

declare(strict_types=1);

namespace Tests\Souk\Support;

use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Booking\Contracts\ShippingCarrier;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\BookedShipment;
use Kanvas\Souk\Shipping\Booking\DataTransferObject\ShipmentDocument;
use Kanvas\Souk\Shipping\Booking\Exceptions\ShippingBookingException;
use Override;
use RuntimeException;

class FakeShippingCarrier implements ShippingCarrier
{
    public const string PROVIDER = 'fake-carrier';

    public int $bookCalls = 0;
    public array $attached = [];

    public function __construct(
        public ?BookedShipment $booked = null,
        public ?string $rejection = null,
        public ?BookedShipment $found = null,
        public bool $failDocuments = false,
    ) {
    }

    #[Override]
    public function provider(): string
    {
        return self::PROVIDER;
    }

    #[Override]
    public function bookingStateField(): string
    {
        return 'fake_carrier_booking_state';
    }

    #[Override]
    public function exceptionClass(): string
    {
        return ShippingBookingException::class;
    }

    #[Override]
    public function prepare(Order $order): array
    {
        return [];
    }

    #[Override]
    public function book(Order $order, array $prepared): BookedShipment
    {
        $this->bookCalls++;

        if ($this->rejection !== null) {
            throw ShippingBookingException::rejected($this->rejection);
        }

        return $this->booked ?? throw new RuntimeException('Carrier timed out');
    }

    #[Override]
    public function lookup(Order $order): ?BookedShipment
    {
        return $this->found;
    }

    #[Override]
    public function attachDocument(Order $order, ShipmentDocument $document): void
    {
        if ($this->failDocuments) {
            throw new RuntimeException('Storage is down');
        }

        $this->attached[] = $document->fileName;
    }

    #[Override]
    public function afterBooked(Order $order, BookedShipment $shipment): void
    {
    }
}
