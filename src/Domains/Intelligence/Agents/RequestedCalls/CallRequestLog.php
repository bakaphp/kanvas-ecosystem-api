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
    /** The runtime didn't answer: the call may be live. */
    public const string UNCONFIRMED = 'unconfirmed';
    /** Under way: the call's first end is still to come. */
    public const array UNDER_WAY = [self::PLACING, self::PLACED, self::UNCONFIRMED];

    /** On a request placed to a colleague (`request_call(user_id)`): the member's user id. */
    public const string TEAM_MEMBER_USER_ID = 'team_member_user_id';

    private const int LOCK_SECONDS = 10;
    private const int LOCK_WAIT_SECONDS = 5;

    /** Statuses that count toward the one-call-a-day limit: the call may have gone out or reached someone. */
    private const array REACHED = [...self::UNDER_WAY, 'answered', 'voicemail'];

    /** A `placing` entry older than this was left by a request that died before dialing finished. */
    private const int PLACING_EXPIRES_MINUTES = 5;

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
     * The latest request on `$localDate` (Y-m-d, company time) once `$limit` requests that day are
     * under way or reached the person; null while fewer are, and always with a limit of 0 (no
     * limit). Unanswered, busy and failed calls don't count: those can be tried again the same day.
     *
     * @return array<string, mixed>|null
     */
    public function reachedOn(string $localDate, int $limit = 1): ?array
    {
        if ($limit <= 0) {
            return null;
        }

        $reached = [];
        foreach ($this->entries() as $entry) {
            $status = $entry['status'] ?? null;
            if (($entry['date'] ?? null) !== $localDate || ! in_array($status, self::REACHED, true)) {
                continue;
            }
            if ($status === self::PLACING && self::isStale($entry)) {
                continue;
            }

            $reached[] = $entry;
        }

        // Newest first: the first is the latest.
        return count($reached) >= $limit ? $reached[0] : null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function isStale(array $entry): bool
    {
        $at = is_string($entry['at'] ?? null) ? strtotime($entry['at']) : false;

        return $at === false || $at < now()->subMinutes(self::PLACING_EXPIRES_MINUTES)->getTimestamp();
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
     * The colleague a request was placed to, or null for a request to a contact.
     *
     * @param array<string, mixed>|null $entry
     */
    public static function teamMemberOf(?array $entry): ?int
    {
        $userId = (int) ($entry[self::TEAM_MEMBER_USER_ID] ?? 0);

        return $userId > 0 ? $userId : null;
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
