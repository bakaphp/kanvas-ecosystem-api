<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

/**
 * The calls requested to a person, kept on them (`voice_call_requests`), newest first. It answers
 * "was this person already reached on request today" and lets the call's outcome find who asked.
 * Every change rewrites the whole list, so writers go through `locked()`.
 */
final class CallRequestLog
{
    public const int MAX_ENTRIES = 20;

    /** Written before dialing, so a status that arrives right away finds its request. */
    public const string PLACING = 'placing';
    public const string PLACED = 'placed';

    private const int LOCK_SECONDS = 10;
    private const int LOCK_WAIT_SECONDS = 5;

    /** Statuses that count toward the one-call-a-day limit: the call went out or reached someone. */
    private const array REACHED = [self::PLACING, self::PLACED, 'answered', 'voicemail'];

    public function __construct(
        private readonly People $people,
    ) {
    }

    /**
     * Run `$callback` holding this person's lock, so a read and the write that follows it aren't
     * interleaved with another writer (the call being placed, its status, its transcript).
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     * @throws LockTimeoutException
     */
    public function locked(callable $callback): mixed
    {
        return Cache::lock("voice-call-requests:{$this->people->getId()}", self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, fn (): mixed => $callback($this));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        $entries = $this->people->get(ConfigurationEnum::VOICE_CALL_REQUESTS->value);

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    /**
     * The request on `$localDate` (Y-m-d, company time) that is under way or reached the person, if
     * any. Unanswered, busy and failed calls don't count: those can be tried again the same day.
     *
     * @return array<string, mixed>|null
     */
    public function reachedOn(string $localDate): ?array
    {
        foreach ($this->entries() as $entry) {
            if (($entry['date'] ?? null) === $localDate && in_array($entry['status'] ?? null, self::REACHED, true)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $ref): ?array
    {
        foreach ($this->entries() as $entry) {
            if (($entry['ref'] ?? null) === $ref) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function add(array $entry): void
    {
        $this->save([$entry, ...$this->entries()]);
    }

    /**
     * Merge `$changes` into the request `$ref`, and set its status when given. With `$onlyIfStatus`
     * nothing changes unless the request is in that status. False when nothing was changed.
     *
     * @param array<string, mixed> $changes
     */
    public function update(
        string $ref,
        array $changes,
        ?string $onlyIfStatus = null,
        ?string $status = null
    ): bool {
        $changed = false;
        $entries = array_map(function (array $entry) use ($ref, $changes, $onlyIfStatus, $status, &$changed): array {
            if (($entry['ref'] ?? null) !== $ref) {
                return $entry;
            }
            if ($onlyIfStatus !== null && ($entry['status'] ?? null) !== $onlyIfStatus) {
                return $entry;
            }
            $changed = true;

            return $status === null ? [...$entry, ...$changes] : [...$entry, ...$changes, 'status' => $status];
        }, $this->entries());

        if ($changed) {
            $this->save($entries);
        }

        return $changed;
    }

    public function remove(string $ref): void
    {
        $this->save(array_filter($this->entries(), fn (array $entry): bool => ($entry['ref'] ?? null) !== $ref));
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     */
    private function save(array $entries): void
    {
        $this->people->set(
            ConfigurationEnum::VOICE_CALL_REQUESTS->value,
            array_slice(array_values($entries), 0, self::MAX_ENTRIES)
        );
    }
}
