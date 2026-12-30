<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Dhl\Exceptions;

use Kanvas\Souk\Shipping\Booking\Exceptions\ShippingBookingException;

class DhlBookingException extends ShippingBookingException
{
    public static function missingConsigneeData(array $fields): static
    {
        return new static('Cannot book DHL, the order is missing: ' . implode(', ', $fields));
    }

    public static function missingCustomsData(array $missingByProduct): static
    {
        $products = array_map(
            fn (string $product, array $fields): string => "{$product} (" . implode(', ', $fields) . ')',
            array_keys($missingByProduct),
            $missingByProduct
        );

        return new static('Cannot book an international DHL shipment, products are missing customs data: ' . implode('; ', $products));
    }

    public static function quoteChanged(string $detail): static
    {
        return new static("The applied DHL quote no longer matches the company configuration: {$detail}");
    }

    public static function pendingWithoutTracking(): static
    {
        return static::possiblyBooked('A DHL booking is pending without a tracking number; it will not be retried automatically to avoid a double charge');
    }

    public static function unconfirmed(string $detail): static
    {
        return static::possiblyBooked("DHL did not confirm the shipment ({$detail}). The booking stays reserved and will not be retried; check in MyDHL whether the shipment exists before booking it by hand");
    }

    public static function rejected(string $detail): static
    {
        return new static("DHL rejected the shipment: {$detail}");
    }
}
