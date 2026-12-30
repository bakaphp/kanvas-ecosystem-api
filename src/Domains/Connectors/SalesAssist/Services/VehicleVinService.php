<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Services;

class VehicleVinService
{
    /**
     * The vehicle's own VIN before one nested in the inventory record the CRM attaches to it. Anything
     * that is not VIN-shaped (a placeholder such as "Not Available" or a row of zeros, a stock number
     * typed in the field) is no VIN at all: two vehicles carrying the same placeholder are not one car,
     * and a placeholder is not a different car from a real VIN.
     */
    public static function fromVehicle(array $vehicle): ?string
    {
        foreach ($vehicle as $key => $item) {
            if (is_string($key) && strtolower($key) === 'vin' && is_string($item)) {
                $vin = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $item));
                if (
                    preg_match('/^(?=.*\d)[A-Z0-9]{11,17}$/', $vin) === 1
                    && count(array_unique(str_split($vin))) > 1
                ) {
                    return $vin;
                }
            }
        }

        foreach ($vehicle as $item) {
            $vin = is_array($item) ? self::fromVehicle($item) : null;
            if ($vin !== null) {
                return $vin;
            }
        }

        return null;
    }
}
