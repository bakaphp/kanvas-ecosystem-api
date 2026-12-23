<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Services;

use Illuminate\Support\Facades\Cache;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;

/**
 * Who hears an event. Read on every ledger write of a company, so a company's subscriptions are
 * kept as one cached map and dropped whenever one of them is saved or deleted.
 */
final class EventSubscriptionRegistry
{
    private const int TTL_SECONDS = 600;

    /**
     * @return list<array{id: int, agent_id: int, instruction: string|null}>
     */
    public static function listeningTo(Event $event): array
    {
        if ($event->companies_id < 1) {
            return [];
        }

        return self::forCompany((int) $event->apps_id, (int) $event->companies_id)[$event->event_type] ?? [];
    }

    public static function forget(int $appId, int $companyId): void
    {
        Cache::forget(self::key($appId, $companyId));
    }

    /**
     * @return array<string, list<array{id: int, agent_id: int, instruction: string|null}>>
     */
    private static function forCompany(int $appId, int $companyId): array
    {
        return Cache::remember(
            self::key($appId, $companyId),
            self::TTL_SECONDS,
            static fn (): array => EventSubscription::query()
                ->where('apps_id', $appId)
                ->where('companies_id', $companyId)
                ->where('is_active', 1)
                ->notDeleted()
                ->orderBy('id')
                ->get(['id', 'agent_id', 'event_type', 'instruction'])
                ->groupBy('event_type')
                ->map(
                    static fn ($subscriptions): array => $subscriptions
                        ->map(static fn (EventSubscription $subscription): array => [
                            'id' => (int) $subscription->id,
                            'agent_id' => (int) $subscription->agent_id,
                            'instruction' => $subscription->instruction,
                        ])
                        ->values()
                        ->all()
                )
                ->all()
        );
    }

    private static function key(int $appId, int $companyId): string
    {
        return 'ledger-event-subscriptions:' . $appId . ':' . $companyId;
    }
}
