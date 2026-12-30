<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Services\AgentThreadService;

class PeopleAgentThreadsQuery
{
    /**
     * The `PeopleAgentThread` list: AgentThreadService's threads with their dates as Carbon, which
     * the DateTime scalar serializes (the history stores ISO-8601 strings).
     *
     * @return list<array<string, mixed>>
     */
    public function get(People $people): array
    {
        return array_map(
            fn (array $thread): array => [
                ...$thread,
                'last_contact_at' => self::date($thread['last_contact_at']),
                'entries' => array_values(array_filter(
                    array_map(
                        fn (array $entry): array => [
                            'channel' => (string) ($entry['channel'] ?? ''),
                            'direction' => $entry['direction'] ?? null,
                            'summary' => (string) ($entry['summary'] ?? ''),
                            'at' => self::date($entry['at'] ?? null),
                        ],
                        $thread['entries'],
                    ),
                    fn (array $entry): bool => $entry['at'] !== null,
                )),
            ],
            AgentThreadService::forPeople($people),
        );
    }

    private static function date(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
