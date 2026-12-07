<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Kanvas\Intelligence\Agents\Services\VoiceRuntimeConfig;

/**
 * Where the voice runtime posts a requested call's status (`callbacks.status_url`). The runtime
 * posts it without credentials, so the path carries an HMAC of the person and the request, keyed
 * with the runtime token: only Kanvas can make one, and a forged or edited path is refused.
 */
final class CallStatusUrl
{
    public const string ROUTE = 'voice.requested-calls.status';

    public static function for(int $peopleId, string $requestRef): string
    {
        return route(self::ROUTE, [
            'people' => $peopleId,
            'ref' => $requestRef,
            'signature' => self::signature($peopleId, $requestRef),
        ]);
    }

    public static function isValid(int $peopleId, string $requestRef, string $signature): bool
    {
        return VoiceRuntimeConfig::apiToken() !== ''
            && hash_equals(self::signature($peopleId, $requestRef), $signature);
    }

    private static function signature(int $peopleId, string $requestRef): string
    {
        return hash_hmac('sha256', "{$peopleId}|{$requestRef}", VoiceRuntimeConfig::apiToken());
    }
}
