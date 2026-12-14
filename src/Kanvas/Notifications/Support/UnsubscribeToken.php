<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Support;

final class UnsubscribeToken
{
    private const string PURPOSE = 'unsubscribe';

    public static function issue(int $usersId, int $appsId): string
    {
        $payload = $usersId . '.' . $appsId;

        return $payload . '.' . MarketingSigner::sign(self::PURPOSE, $payload);
    }

    public static function parse(string $token): ?array
    {
        if (preg_match('/^(\d+)\.(\d+)\.([a-f0-9]{64})$/', $token, $parts) !== 1) {
            return null;
        }

        [, $usersId, $appsId, $signature] = $parts;

        if (! MarketingSigner::verify(self::PURPOSE, $usersId . '.' . $appsId, $signature)) {
            return null;
        }

        return ['usersId' => (int) $usersId, 'appsId' => (int) $appsId];
    }

    public static function url(int $usersId, int $appsId): string
    {
        return url('/notifications/unsubscribe/' . self::issue($usersId, $appsId));
    }
}
