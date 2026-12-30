<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls;

use Carbon\CarbonImmutable;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Users\Models\Users;

/**
 * The calls one person asked for today (company time), read back from the request logs on the people
 * called (`voice_call_requests`): what `requested_call_status` answers with. Only that person's own
 * requests, newest first, at most MAX. Without a person, the people looked at are the company's whose
 * log was written today, the only ones that can hold a request from today.
 *
 * @phpstan-type RequestedCall array{
 *     people_id: int,
 *     name: string,
 *     status: string,
 *     reason: string,
 *     requested_at: ?string,
 *     ended_at: ?string,
 *     summary: ?string,
 *     under_way: bool
 * }
 */
final readonly class RequestedCallsOfRequester
{
    public const int MAX = 5;

    /** People whose log changed today, newest first: far more than one person asks for in a day. */
    private const int MAX_PEOPLE = 50;

    public function __construct(
        private Users $requester,
        private Apps $app,
        private Companies $company,
    ) {
    }

    /**
     * @return list<RequestedCall>
     */
    public function today(?People $people = null): array
    {
        $hours = new CallingHours($this->company);
        $timezone = $hours->timezone();
        $now = CarbonImmutable::instance($hours->now());
        $today = $now->toDateString();

        $calls = [];
        foreach ($people !== null ? [$people] : $this->peopleWithRequestsSince($now->startOfDay()) as $person) {
            foreach (new CallRequestLog($person)->entries() as $entry) {
                $mine = (int) ($entry['requested_by'] ?? 0) === $this->requester->getId();
                if (! $mine || ($entry['date'] ?? null) !== $today) {
                    continue;
                }

                $calls[] = [
                    'at' => (string) ($entry['at'] ?? ''),
                    'call' => self::describe($person, $entry, $timezone),
                ];
            }
        }

        usort($calls, fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return array_column(array_slice($calls, 0, self::MAX), 'call');
    }

    /**
     * @return iterable<People>
     */
    private function peopleWithRequestsSince(CarbonImmutable $since): iterable
    {
        $ids = AppsCustomFields::query()
            ->where('companies_id', $this->company->getId())
            ->where('model_name', People::class)
            ->where('name', ConfigurationEnum::VOICE_CALL_REQUESTS->value)
            ->where('updated_at', '>=', $since->utc())
            ->orderByDesc('updated_at')
            ->limit(self::MAX_PEOPLE)
            ->pluck('entity_id')
            ->all();

        if ($ids === []) {
            return [];
        }

        return People::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->notDeleted()
            ->whereIn('id', $ids)
            ->get();
    }

    /**
     * @param array<string, mixed> $entry
     * @return RequestedCall
     */
    private static function describe(People $people, array $entry, string $timezone): array
    {
        $status = (string) ($entry['status'] ?? '');
        $endedAt = is_string($entry['ended_at'] ?? null)
            ? CarbonImmutable::parse($entry['ended_at'])->setTimezone($timezone)->format('H:i')
            : null;
        $summary = is_string($entry['summary'] ?? null) && trim($entry['summary']) !== '' ? $entry['summary'] : null;

        return [
            'people_id' => $people->getId(),
            'name' => $people->getDisplayName(),
            'status' => $status,
            'reason' => (string) ($entry['reason'] ?? ''),
            'requested_at' => is_string($entry['local_time'] ?? null) ? $entry['local_time'] : null,
            'ended_at' => $endedAt,
            'summary' => $summary,
            'under_way' => in_array($status, CallRequestLog::UNDER_WAY, true),
        ];
    }
}
