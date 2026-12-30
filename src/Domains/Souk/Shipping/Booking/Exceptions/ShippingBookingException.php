<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Booking\Exceptions;

use Exception;

class ShippingBookingException extends Exception
{
    private bool $mayExistAtCarrier = false;

    public function mayExistAtCarrier(): bool
    {
        return $this->mayExistAtCarrier;
    }

    public static function rejected(string $detail): static
    {
        return new static("The carrier rejected the shipment: {$detail}");
    }

    public static function pendingWithoutTracking(): static
    {
        return static::possiblyBooked('A booking is pending without a tracking number; it will not be retried automatically to avoid a double charge');
    }

    public static function unconfirmed(string $detail): static
    {
        return static::possiblyBooked("The carrier did not confirm the shipment ({$detail}). The booking stays reserved and will not be retried; check with the carrier whether the shipment exists before booking it by hand");
    }

    protected static function possiblyBooked(string $message): static
    {
        $exception = new static($message);
        $exception->mayExistAtCarrier = true;

        return $exception;
    }
}
