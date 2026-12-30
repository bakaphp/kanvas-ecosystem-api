<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Support\Facades\Redis;

/**
 * A stop request for a thread, kept in Redis because the request lands on a web worker and the turn
 * runs on a queue worker. It names the turn that held the thread when the person pressed Stop, so a stop
 * that arrives as a reply goes out cannot cancel the message after it. With no holder (a turn still
 * queued, a wake, the sync chat) it is for whichever turn checks next, until the person writes again.
 */
final readonly class AgentTurnCancellationService
{
    private const string PREFIX = 'kanvas:agent-turn:cancel:';

    /** Bounds a stop nobody consumed. */
    private const int TTL_SECONDS = 300;

    private const string NEXT_TURN = 'next';

    private AgentThreadInboxService $thread;

    private string $prefix;

    public function __construct(string $threadId, int $agentId)
    {
        $this->thread = new AgentThreadInboxService($threadId, $agentId);
        $this->prefix = self::PREFIX . $agentId . ':' . $threadId . ':';
    }

    public function request(): void
    {
        Redis::connection()->setex($this->runningTurnKey(), self::TTL_SECONDS, '1');
    }

    public function isRequested(): bool
    {
        return (int) Redis::connection()->exists($this->nextTurnKey(), $this->runningTurnKey()) > 0;
    }

    public function clear(): void
    {
        Redis::connection()->del($this->nextTurnKey(), $this->runningTurnKey());
    }

    /** A new message is never what an earlier stop was for. A stop that names a running turn stays. */
    public function clearForNewMessage(): void
    {
        Redis::connection()->del($this->nextTurnKey());
    }

    private function nextTurnKey(): string
    {
        return $this->prefix . self::NEXT_TURN;
    }

    private function runningTurnKey(): string
    {
        return $this->prefix . ($this->thread->holder() ?? self::NEXT_TURN);
    }
}
