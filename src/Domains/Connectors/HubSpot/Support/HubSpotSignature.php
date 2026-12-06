<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Support\Str;
use Illuminate\Http\Request;

/**
 * HubSpot's v3 request signature: base64(HMAC-SHA256(client secret, METHOD + URI + body + timestamp)).
 * Kanvas's own app secret signs every customer's events, since they all come from one app.
 */
final class HubSpotSignature
{
    /**
     * HubSpot's timestamp is in milliseconds; a request older than five minutes is refused.
     */
    private const int MAX_AGE_MS = 300_000;

    /**
     * Only these are decoded in the URI before signing; the `?` that starts the query string stays.
     */
    private const array DECODED = [
        '%3A' => ':',
        '%2F' => '/',
        '%3F' => '?',
        '%40' => '@',
        '%21' => '!',
        '%24' => '$',
        '%27' => "'",
        '%28' => '(',
        '%29' => ')',
        '%2A' => '*',
        '%2C' => ',',
        '%3B' => ';',
    ];

    public static function fromRequest(Request $request): bool
    {
        return self::isValid(
            method: $request->method(),
            uri: $request->getSchemeAndHttpHost() . $request->getRequestUri(),
            body: $request->getContent(),
            timestamp: (string) $request->headers->get('X-HubSpot-Request-Timestamp', ''),
            signature: (string) $request->headers->get('X-HubSpot-Signature-v3', ''),
            secret: (string) Str::trimToNull((string) config('services.hubspot.client_secret')),
        );
    }

    public static function isValid(
        string $method,
        string $uri,
        string $body,
        string $timestamp,
        string $signature,
        string $secret,
        ?int $nowMs = null,
    ): bool {
        if ($secret === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        $now = $nowMs ?? (int) floor(microtime(true) * 1000);

        if (abs($now - (int) $timestamp) > self::MAX_AGE_MS) {
            return false;
        }

        $source = strtoupper($method) . self::decodeUri($uri) . $body . $timestamp;

        return hash_equals(base64_encode(hash_hmac('sha256', $source, $secret, true)), $signature);
    }

    private static function decodeUri(string $uri): string
    {
        return str_ireplace(array_keys(self::DECODED), array_values(self::DECODED), $uri);
    }
}
