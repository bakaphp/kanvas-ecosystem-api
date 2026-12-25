<?php

declare(strict_types=1);

namespace Kanvas\Auth\Support;

use Illuminate\Support\Str;

/**
 * The token opens with its expiry as a unix timestamp. Changing it changes the hash, so the
 * expiry needs no column of its own.
 */
final class PasswordResetToken
{
    private const int LIFETIME_MINUTES = 60;
    private const int TIMESTAMP_LENGTH = 10;

    public static function issue(): string
    {
        return now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp() . Str::random(50);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isExpired(string $token): bool
    {
        return (int) substr($token, 0, self::TIMESTAMP_LENGTH) < now()->getTimestamp();
    }
}
