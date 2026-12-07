<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

/**
 * The calls requested to a person, kept on them (`voice_call_requests`), newest first. It answers
 * "was this person already called on request today" and lets the call's outcome find who asked.
 */
final class CallRequestLog
{
    public const int MAX_ENTRIES = 20;

    public function __construct(
        private readonly People $people,
    ) {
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
     * The request placed on `$localDate` (Y-m-d, company time), if any.
     *
     * @return array<string, mixed>|null
     */
    public function placedOn(string $localDate): ?array
    {
        foreach ($this->entries() as $entry) {
            if (($entry['date'] ?? null) === $localDate) {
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
        $entries = array_slice([$entry, ...$this->entries()], 0, self::MAX_ENTRIES);
        $this->people->set(ConfigurationEnum::VOICE_CALL_REQUESTS->value, $entries);
    }
}
