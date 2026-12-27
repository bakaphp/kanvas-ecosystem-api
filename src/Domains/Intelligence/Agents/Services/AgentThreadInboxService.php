<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Illuminate\Cache\Lock;
use Illuminate\Cache\PhpRedisLock;
use Illuminate\Cache\RedisLock;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * The messages waiting for one agent on one thread, and the hold that lets a single turn answer them at a
 * time. Kept in Redis beside the queue that carries the turns, so a message waits as safely as its job.
 */
final readonly class AgentThreadInboxService
{
    private const string PREFIX = 'kanvas:agent-thread:';

    /**
     * How long a hold outlives the last step of its turn. Matches Neuron's run lease, so a worker that
     * died stops blocking its thread in both places at once.
     */
    private const int HOLD_SECONDS = 600;

    private const int KEEP_SECONDS = 86400;

    public function __construct(
        public string $threadId,
        public int $agentId,
    ) {
    }

    /**
     * @param string $group messages of the same group may share a turn: one person, one place to reply
     * @param array<string, mixed> $message
     */
    public function push(string $group, array $message): void
    {
        $entry = [
            'id' => (string) Str::ulid(),
            'group' => $group,
            'queued_at' => time(),
            'message' => $message,
        ];

        Redis::connection()->rpush($this->key('inbox'), json_encode($entry, JSON_THROW_ON_ERROR));
        Redis::connection()->expire($this->key('inbox'), self::KEEP_SECONDS);
    }

    /**
     * The oldest waiting message and every other one of its group. Only the holder may take.
     *
     * @return list<array{id: string, group: string, queued_at: int, message: array<string, mixed>}>
     */
    public function takeNext(): array
    {
        $oldest = Redis::connection()->lindex($this->key('inbox'), 0);

        return is_string($oldest)
            ? $this->take(json_decode($oldest, true, flags: JSON_THROW_ON_ERROR)['group'])
            : [];
    }

    /**
     * Everything one group has waiting. Only the holder may take.
     *
     * @return list<array{id: string, group: string, queued_at: int, message: array<string, mixed>}>
     */
    public function take(string $group): array
    {
        $taken = [];

        foreach (Redis::connection()->lrange($this->key('inbox'), 0, -1) as $raw) {
            $entry = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);

            if ($entry['group'] !== $group) {
                continue;
            }

            // Zero when a turn that outlived its hold is reading beside the new holder.
            if ((int) Redis::connection()->lrem($this->key('inbox'), 1, $raw) === 1) {
                $taken[] = $entry;
            }
        }

        return $taken;
    }

    /**
     * @param list<array<string, mixed>> $entries as takeNext() returned them
     */
    public function putBack(array $entries): void
    {
        foreach (array_reverse($entries) as $entry) {
            Redis::connection()->lpush($this->key('inbox'), json_encode($entry, JSON_THROW_ON_ERROR));
        }

        Redis::connection()->expire($this->key('inbox'), self::KEEP_SECONDS);
    }

    public function isEmpty(): bool
    {
        return (int) Redis::connection()->llen($this->key('inbox')) === 0;
    }

    /**
     * Not Cache::lock(): the hold is extended by middleware that never sees the lock object, so it has to
     * live on a key this class can reach.
     *
     * @return Lock|null released by the caller when its turn ends; null while another turn holds the thread
     */
    public function hold(): ?Lock
    {
        $redis = Redis::connection();
        $lock = $redis instanceof PhpRedisConnection
            ? new PhpRedisLock($redis, $this->key('hold'), self::HOLD_SECONDS)
            : new RedisLock($redis, $this->key('hold'), self::HOLD_SECONDS);

        return $lock->acquire() ? $lock : null;
    }

    /** Names the turn that holds the thread, null when none does. */
    public function holder(): ?string
    {
        $owner = Redis::connection()->get($this->key('hold'));

        return is_string($owner) ? $owner : null;
    }

    /** A no-op when nothing holds the thread: a turn that did not come from the inbox has no hold. */
    public function extendHold(): void
    {
        Redis::connection()->expire($this->key('hold'), self::HOLD_SECONDS);
    }

    /** One check at a time is enough, however many messages arrive during a turn. */
    public function claimCheck(int $seconds): bool
    {
        return (bool) Redis::connection()->set($this->key('check'), '1', 'EX', $seconds, 'NX');
    }

    public function clearCheck(): void
    {
        Redis::connection()->del($this->key('check'));
    }

    private function key(string $name): string
    {
        return self::PREFIX . $name . ':' . $this->agentId . ':' . $this->threadId;
    }
}
