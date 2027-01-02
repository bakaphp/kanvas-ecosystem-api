<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Support;

use Kanvas\Notifications\Exceptions\SigningSecretNotConfigured;

final class MarketingSigner
{
    public static function isConfigured(): bool
    {
        return self::secretOrNull('signing_secret') !== null;
    }

    public static function sign(string $purpose, string $payload): string
    {
        $secret = self::secretOrNull('signing_secret') ?? throw new SigningSecretNotConfigured();

        return self::hmac($purpose, $payload, $secret);
    }

    public static function verify(string $purpose, string $payload, string $signature): bool
    {
        $current = self::secretOrNull('signing_secret') ?? throw new SigningSecretNotConfigured();

        foreach ([$current, self::secretOrNull('previous_signing_secret')] as $secret) {
            if ($secret !== null && hash_equals(self::hmac($purpose, $payload, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function hmac(string $purpose, string $payload, string $secret): string
    {
        return hash_hmac('sha256', $purpose . '|' . $payload, $secret);
    }

    private static function secretOrNull(string $key): ?string
    {
        $secret = config('campaigns.' . $key);

        return is_string($secret) && $secret !== '' ? $secret : null;
    }
}
