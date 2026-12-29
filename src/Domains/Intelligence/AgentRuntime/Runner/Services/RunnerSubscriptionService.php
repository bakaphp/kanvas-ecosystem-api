<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use Throwable;

/**
 * A stream on the machine (opencode's event bus) that the machine's kanvas-agent follows and pushes
 * here, so no worker in Kanvas holds a connection open for it. The subscription is a Redis key: what
 * the events are for, and the one machine allowed to post them.
 */
class RunnerSubscriptionService
{
    /** The agent stops on its own at max_seconds; the key outlives that so its last batch still lands. */
    private const int GRACE_SECONDS = 300;

    public function __construct(
        private readonly AgentMachine $machine,
        private readonly ?RunnerCommandService $commands = null,
    ) {
    }

    /**
     * @param array<string, int|string> $context what the events belong to, handed back with each batch
     */
    public function subscribe(
        string $url,
        ?string $username,
        ?string $password,
        int $maxSeconds,
        array $context
    ): string {
        $id = (string) Str::ulid();

        Redis::setex($this->key($id), $maxSeconds + self::GRACE_SECONDS, (string) json_encode([
            'machine_id' => $this->machine->getId(),
            'context' => $context,
        ]));

        try {
            $this->commands()->send('events.subscribe', [
                'subscription_id' => $id,
                'url' => $url,
                'username' => $username,
                'password' => $password,
                'max_seconds' => $maxSeconds,
            ], 30);
        } catch (Throwable $e) {
            Redis::del($this->key($id));

            throw $e;
        }

        return $id;
    }

    /**
     * @return array<string, mixed>|null null for an unknown subscription or another machine's
     */
    public function contextFor(string $id): ?array
    {
        $stored = json_decode((string) Redis::get($this->key($id)), true);

        if (! is_array($stored) || (int) ($stored['machine_id'] ?? 0) !== $this->machine->getId()) {
            return null;
        }

        return (array) ($stored['context'] ?? []);
    }

    /**
     * Forgetting the key is what stops it: the agent's next post is refused and it closes the stream. Only this
     * machine's own: a machine posting to someone else's id must not end their stream.
     */
    public function forget(string $id): void
    {
        if ($this->contextFor($id) !== null) {
            Redis::del($this->key($id));
        }
    }

    private function key(string $id): string
    {
        return 'runner:subscription:' . $id;
    }

    private function commands(): RunnerCommandService
    {
        return $this->commands ?? new RunnerCommandService($this->machine);
    }
}
