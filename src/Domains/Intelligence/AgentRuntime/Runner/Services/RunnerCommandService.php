<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Runner\Services;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Exceptions\AgentRuntimeUnreachableException;
use Kanvas\Intelligence\AgentRuntime\Runner\Events\RunnerCommandQueued;
use Kanvas\Intelligence\AgentRuntime\Runner\Exceptions\RunnerCommandFailedException;
use Kanvas\Intelligence\Agents\Models\AgentMachine;
use stdClass;
use Throwable;

/**
 * Kanvas's half of the kanvas-agent command channel. A command waits in Redis and Pusher only rings
 * the machine's doorbell (a Pusher message caps at 10 KB and is never replayed, so it cannot carry the
 * command itself); the agent fetches what is pending over HTTPS and posts each result, and the caller
 * blocks on the result as it would on an SSH channel.
 */
class RunnerCommandService
{
    public const string DOORBELL_EVENT = 'runner.command';

    private const int MAX_PENDING_BATCH = 20;
    private const int RESULT_TTL_SECONDS = 120;

    /** Room for the doorbell, the agent's fetch and the result post on top of the command's own time. */
    private const int TRANSIT_SECONDS = 15;

    public function __construct(
        private readonly AgentMachine $machine,
    ) {
    }

    public static function channelFor(AgentMachine $machine): string
    {
        return 'runner-machine.' . $machine->uuid;
    }

    /**
     * Same contract as `SshClient::exec()`: stdout and stderr together, a non-zero exit is output like
     * any other, not an exception.
     */
    public function shell(string $script, int $timeoutSeconds): string
    {
        $data = $this->send(
            'shell.exec',
            ['script' => $script, 'timeout_seconds' => $timeoutSeconds],
            $timeoutSeconds
        );

        return (string) base64_decode((string) ($data['output_base64'] ?? ''), true);
    }

    /**
     * Like `shell()`, but `$onChunk` sees the output as the machine produces it. `$onChunk` returning
     * true ends the call early: the machine's next chunk is then refused and it kills the command.
     */
    public function shellStream(string $script, int $timeoutSeconds, Closure $onChunk): void
    {
        $id = $this->queue(
            'shell.exec',
            ['script' => $script, 'timeout_seconds' => $timeoutSeconds, 'stream' => true],
            $timeoutSeconds
        );
        $deadline = microtime(true) + $timeoutSeconds + self::TRANSIT_SECONDS;

        try {
            while (($entry = $this->await($id, (int) ceil($deadline - microtime(true)))) !== null) {
                if (array_key_exists('chunk', $entry)) {
                    if ($onChunk((string) base64_decode((string) $entry['chunk'], true)) === true) {
                        return;
                    }

                    continue;
                }

                // Whatever the machine could not stream comes back with the result.
                $rest = (string) base64_decode((string) ($this->resultData('shell.exec', $entry)['output_base64'] ?? ''), true);

                if ($rest !== '') {
                    $onChunk($rest);
                }

                return;
            }
        } finally {
            Redis::del($this->commandKey($id));
        }

        throw new AgentRuntimeUnreachableException(
            'Machine ' . $this->machine->name . ' did not finish streaming shell.exec in time.'
        );
    }

    public function readFile(string $path): string
    {
        $data = $this->send('fs.read', ['path' => $path], 60);

        return (string) base64_decode((string) ($data['content_base64'] ?? ''), true);
    }

    public function writeFile(string $path, string $content): void
    {
        $this->send('fs.write', ['path' => $path, 'content_base64' => base64_encode($content)], 60);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the result's data
     */
    public function send(string $type, array $payload, int $timeoutSeconds): array
    {
        $id = $this->queue($type, $payload, $timeoutSeconds);

        try {
            $result = $this->await($id, $timeoutSeconds + self::TRANSIT_SECONDS);
        } finally {
            // A command the agent has not fetched yet must not run after its caller gave up.
            Redis::del($this->commandKey($id));
        }

        if ($result === null) {
            throw new AgentRuntimeUnreachableException(
                'Machine ' . $this->machine->name . ' did not answer ' . $type . ' in time.'
            );
        }

        return $this->resultData($type, $result);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function resultData(string $type, array $result): array
    {
        if (($result['ok'] ?? false) !== true) {
            throw new RunnerCommandFailedException(
                $type . ' failed on machine ' . $this->machine->name . ': ' . (string) ($result['error'] ?? 'no error given')
            );
        }

        return is_array($result['data'] ?? null) ? $result['data'] : [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return string the command id
     */
    public function queue(string $type, array $payload, int $timeoutSeconds): string
    {
        // A session keeps one client for minutes while heartbeats land in the database, not on this copy.
        if (! $this->machine->isRunnerOnline()) {
            $this->machine->refresh();
        }

        $this->machine->assertRunnerOnline();

        $id = (string) Str::ulid();
        $lifetime = $timeoutSeconds + self::TRANSIT_SECONDS + self::RESULT_TTL_SECONDS;

        Redis::setex($this->commandKey($id), $lifetime, (string) json_encode([
            'id' => $id,
            'machine_id' => $this->machine->getId(),
            'type' => $type,
            'payload' => $payload,
            'timeout_seconds' => $timeoutSeconds,
        ]));
        Redis::rpush($this->pendingKey(), $id);
        Redis::expire($this->pendingKey(), 86400);

        $this->ringDoorbell($id);

        return $id;
    }

    /**
     * The next entry for a command: a streamed `{chunk}` or the final `{ok, data, error}`.
     *
     * @return array<string, mixed>|null null when nothing arrived in time
     */
    public function await(string $id, int $seconds): ?array
    {
        $deadline = microtime(true) + $seconds;

        // Short blocking pops: one long BLPOP would outlive the Redis client's read timeout.
        while (($remaining = $deadline - microtime(true)) > 0) {
            $popped = Redis::blpop([$this->resultKey($id)], (int) max(1, min(5, ceil($remaining))));

            if (is_array($popped) && isset($popped[1])) {
                $decoded = json_decode((string) $popped[1], true);

                return is_array($decoded) ? $decoded : null;
            }
        }

        return null;
    }

    /**
     * Hands each pending command out once.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(): array
    {
        $commands = [];

        for ($i = 0; $i < self::MAX_PENDING_BATCH; $i++) {
            $id = Redis::lpop($this->pendingKey());

            if (! is_string($id) || $id === '') {
                break;
            }

            $command = $this->command($id);

            if ($command === null) {
                continue;
            }

            unset($command['machine_id']);
            $command['payload'] = $command['payload'] === [] ? new stdClass() : $command['payload'];
            $commands[] = $command;
        }

        return $commands;
    }

    /**
     * False when nobody is waiting any more: the caller timed out, or the id is not this machine's.
     *
     * @param array<string, mixed> $result
     */
    public function complete(string $id, array $result): bool
    {
        return $this->pushResult($id, $result);
    }

    public function appendChunk(string $id, string $chunkBase64): bool
    {
        return $this->pushResult($id, ['chunk' => $chunkBase64]);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function pushResult(string $id, array $entry): bool
    {
        if ($this->command($id) === null) {
            return false;
        }

        Redis::rpush($this->resultKey($id), (string) json_encode($entry));
        Redis::expire($this->resultKey($id), self::RESULT_TTL_SECONDS);

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function command(string $id): ?array
    {
        $raw = Redis::get($this->commandKey($id));

        if (! is_string($raw)) {
            return null;
        }

        $command = json_decode($raw, true);

        if (! is_array($command) || (int) ($command['machine_id'] ?? 0) !== $this->machine->getId()) {
            return null;
        }

        return $command;
    }

    private function ringDoorbell(string $id): void
    {
        try {
            broadcast(new RunnerCommandQueued($this->machine, $id));
        } catch (Throwable $e) {
            // The agent also drains on every heartbeat, so a lost doorbell costs latency, not the command.
            Log::warning('kanvas-agent doorbell failed', [
                'machine' => $this->machine->uuid,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function commandKey(string $id): string
    {
        return 'runner:command:' . $id;
    }

    private function resultKey(string $id): string
    {
        return 'runner:result:' . $id;
    }

    private function pendingKey(): string
    {
        return 'runner:pending:' . $this->machine->getId();
    }
}
