<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Support;

/**
 * How an outgoing meeting webhook is signed: HMAC-SHA256, keyed with the company's secret, over
 * `{timestamp}.{raw body}`. The timestamp is inside the signed string, so a captured request cannot
 * be replayed later under a fresh one: a receiver refuses a timestamp older than it tolerates.
 */
final class MeetingWebhookSignature
{
    public const string SIGNATURE_HEADER = 'X-Kanvas-Signature';
    public const string TIMESTAMP_HEADER = 'X-Kanvas-Timestamp';
    public const string EVENT_HEADER = 'X-Kanvas-Event';
    public const string DELIVERY_HEADER = 'X-Kanvas-Delivery';

    private const string SCHEME = 'sha256=';

    public static function sign(string $body, int $timestamp, string $secret): string
    {
        return self::SCHEME . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }
}
