<?php

declare(strict_types=1);

namespace Kanvas\Connectors\DealerAppCenter\Support;

class Vin
{
    private const array VALUES = [
        'A' => 1, 'B' => 2, 'C' => 3, 'D' => 4, 'E' => 5, 'F' => 6, 'G' => 7, 'H' => 8,
        'J' => 1, 'K' => 2, 'L' => 3, 'M' => 4, 'N' => 5, 'P' => 7, 'R' => 9,
        'S' => 2, 'T' => 3, 'U' => 4, 'V' => 5, 'W' => 6, 'X' => 7, 'Y' => 8, 'Z' => 9,
    ];

    private const array WEIGHTS = [8, 7, 6, 5, 4, 3, 2, 10, 0, 9, 8, 7, 6, 5, 4, 3, 2];

    public static function normalize(?string $vin): string
    {
        return strtoupper(trim((string) $vin));
    }

    /**
     * The check digit (position 9) is mandatory for every vehicle sold in the US and its territories
     * (49 CFR 565), whatever country built it.
     */
    public static function isValid(string $vin): bool
    {
        if (! preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $vin)) {
            return false;
        }

        return $vin[8] === self::checkDigit($vin);
    }

    /**
     * What position 9 must hold for the other 16 characters; position 9 itself weighs 0.
     */
    public static function checkDigit(string $vin): string
    {
        $sum = 0;
        foreach (str_split($vin) as $position => $char) {
            $sum += (ctype_digit($char) ? (int) $char : self::VALUES[$char]) * self::WEIGHTS[$position];
        }

        $remainder = $sum % 11;

        return $remainder === 10 ? 'X' : (string) $remainder;
    }
}
