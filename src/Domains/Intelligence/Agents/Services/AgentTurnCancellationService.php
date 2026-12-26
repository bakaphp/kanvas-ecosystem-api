<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Support\Facades\Redis;

/**
 * A stop request for a thread, kept in Redis because the request lands on a web worker and the turn
 * runs on a queue worker. The flag is checked by CancelsOnRequestMiddleware before every inference
 * and every tool call, and cleared by RunNeuronChatAction when the turn ends, cancelled or not, so a
 * stop that arrives after the reply cannot cancel the next turn. The TTL bounds a stop nobody consumed.
 *
 * A thread several people share (AI Assist) is stopped by question instead. That flag is never
 * cleared and lives long: no other turn reads it, and the question may still be waiting in line.
 */
final class AgentTurnCancellationService
{
    private const string PREFIX = 'kanvas:agent-turn:cancel:';

    private const int TTL_SECONDS = 300;

    private const string QUESTION_PREFIX = self::PREFIX . 'question:';

    private const int QUESTION_TTL_SECONDS = 86400;

    public static function request(string $threadId): void
    {
        Redis::connection()->setex(self::PREFIX . $threadId, self::TTL_SECONDS, (string) time());
    }

    public static function isRequested(string $threadId): bool
    {
        return (bool) Redis::connection()->exists(self::PREFIX . $threadId);
    }

    public static function requestForQuestion(int $messageId): void
    {
        Redis::connection()->setex(self::QUESTION_PREFIX . $messageId, self::QUESTION_TTL_SECONDS, (string) time());
    }

    public static function isRequestedForQuestion(int $messageId): bool
    {
        return (bool) Redis::connection()->exists(self::QUESTION_PREFIX . $messageId);
    }

    public static function clear(string $threadId): void
    {
        Redis::connection()->del(self::PREFIX . $threadId);
    }
}
