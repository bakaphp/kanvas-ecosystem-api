<?php

declare(strict_types=1);

namespace Baka\Support;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Throwable;
use ValueError;

class DateHelper
{
    public static function detectDateFormat(string $dateString): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateString)) {
            return 'Y-m-d';
        } elseif (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $dateString)) {
            return 'm/d/Y';
        } elseif (preg_match('/^\d{2}-\d{2}-\d{4}$/', $dateString)) {
            return 'm-d-Y';
        } elseif (preg_match('/^\d{2}\/\d{2}\/\d{2}$/', $dateString)) {
            return 'm/d/y';
        }

        return null;
    }

    public static function parseYmd(string $value): ?DateTimeImmutable
    {
        return self::parseStrict($value);
    }

    /**
     * Only a value written exactly in that format: "2026-1-5" is not a `Y-m-d` date, and neither is
     * anything that is not a string.
     */
    public static function parseStrict(mixed $value, string $format = 'Y-m-d'): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $date = self::parseExact($value, $format);

        return $date?->format($format) === $value ? $date : null;
    }

    /**
     * Unlike `createFromFormat()`, refuses a date that does not exist instead of rolling it over:
     * `31/02/2026` would become March 3, and `13/02/2026` read as m/d/Y would become January 2027.
     */
    public static function parseExact(string $value, string $format): ?DateTimeImmutable
    {
        try {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        } catch (ValueError) {
            return null;
        }

        return $date === false || self::rolledOver() ? null : $date;
    }

    public static function parseCarbonStrict(string $value): ?Carbon
    {
        try {
            $date = Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }

        return self::rolledOver() ? null : $date;
    }

    private static function rolledOver(): bool
    {
        $errors = DateTime::getLastErrors();

        return $errors !== false && $errors['warning_count'] > 0;
    }

    public static function normalizeDate(string $date, string $timezone = 'UTC', string $format = 'Y-m-d'): ?string
    {
        if ($date === '') {
            return null;
        }

        try {
            return Carbon::parse($date, $timezone)->format($format);
        } catch (Throwable) {
            return null;
        }
    }

    public static function normalizeTime(string $time, string $format = 'H:i:s'): ?string
    {
        if ($time === '') {
            return null;
        }

        try {
            return Carbon::parse($time)->format($format);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Parses a "years.months" duration string (e.g. "3.6" → 3 years, 6 months)
     * as used by the credit-app form fields (time at address, years employed).
     *
     * @return array{years: int, months: int}
     */
    public static function parseDuration(mixed $duration): array
    {
        if (empty($duration)) {
            return ['years' => 0, 'months' => 0];
        }

        $parts = explode('.', (string) $duration);

        return [
            'years' => (int) ($parts[0] ?? 0),
            'months' => (int) ($parts[1] ?? 0),
        ];
    }

    /**
     * Returns the timezone only when DateTimeZone accepts it, null otherwise.
     *
     * Tenant-supplied zones include strings that look IANA but aren't —
     * `America/Indiana` without its city suffix, `Eastern Time` — and those
     * throw wherever they eventually reach Carbon, far from where they were
     * read. Validate at the read, let each caller pick its own fallback.
     */
    public static function validTimezone(mixed $timezone): ?string
    {
        if (! is_string($timezone)) {
            return null;
        }

        $timezone = trim($timezone);

        if ($timezone === '') {
            return null;
        }

        try {
            new DateTimeZone($timezone);
        } catch (Throwable) {
            return null;
        }

        return $timezone;
    }

    // Returns null instead of throwing on garbage / non-strings / empty input.
    public static function tryParseCarbon(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
