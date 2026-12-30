<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Exceptions;

use Kanvas\Souk\Shipping\Booking\Exceptions\ShippingBookingException;

class DomexBookingException extends ShippingBookingException
{
    public static function missingRecipientData(array $fields): static
    {
        return new static('Cannot book Domex, the order is missing: ' . implode(', ', $fields));
    }

    public static function provinceNotMapped(string $province): static
    {
        return new static("Cannot book Domex, the province \"{$province}\" has no Domex code");
    }

    public static function missingProduct(): static
    {
        return new static('Cannot book Domex, the order carries no Domex service (freight product)');
    }

    public static function pendingWithoutTracking(): static
    {
        return static::possiblyBooked('A Domex booking is pending without a guide; it will not be retried automatically to avoid a second guide');
    }

    public static function unconfirmed(string $detail): static
    {
        return static::possiblyBooked("Domex did not confirm the order ({$detail}). The booking stays reserved and will not be retried; check in Enviamex whether the guide exists before booking it by hand");
    }

    public static function rejected(string $detail): static
    {
        return new static("Domex rejected the order: {$detail}");
    }
}
