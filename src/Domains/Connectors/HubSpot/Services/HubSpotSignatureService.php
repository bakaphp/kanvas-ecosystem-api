<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Services;

use Illuminate\Http\Request;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Workflow\Models\ReceiverWebhook;

final class HubSpotSignatureService
{
    private const int REPLAY_WINDOW_SECONDS = 300;

    public static function isValidRequest(Request $request, ReceiverWebhook $receiver): bool
    {
        $appSecret = (string) $receiver->company->get(ConfigurationEnum::APP_SECRET->value);
        if ($appSecret === '') {
            return false;
        }

        return self::isValid(
            method: $request->method(),
            uri: $request->getSchemeAndHttpHost() . $request->getRequestUri(),
            body: $request->getContent(),
            timestamp: (string) $request->headers->get('x-hubspot-request-timestamp', ''),
            signature: (string) $request->headers->get('x-hubspot-signature-v3', ''),
            appSecret: $appSecret,
        );
    }

    public static function isValid(
        string $method,
        string $uri,
        string $body,
        string $timestamp,
        string $signature,
        string $appSecret,
        ?int $now = null,
    ): bool {
        if ($timestamp === '' || $signature === '' || $appSecret === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > self::REPLAY_WINDOW_SECONDS) {
            return false;
        }

        $source = strtoupper($method) . rawurldecode($uri) . $body . $timestamp;
        $expected = base64_encode(hash_hmac('sha256', $source, $appSecret, true));

        return hash_equals($expected, $signature);
    }
}
