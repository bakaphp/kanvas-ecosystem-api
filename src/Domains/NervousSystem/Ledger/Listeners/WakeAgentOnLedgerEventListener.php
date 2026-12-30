<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Listeners;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\LedgerConfigurationEnum;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventAppended;
use Kanvas\NervousSystem\Ledger\Jobs\WakeAgentForLedgerEventJob;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;
use Kanvas\NervousSystem\Ledger\Services\EventSubscriptionRegistry;
use Kanvas\NervousSystem\Ledger\Support\LedgerWakeScope;
use Throwable;

/**
 * Wakes every agent subscribed to the event's type, the way `WakeAgentOnPlanChangeListener` wakes a
 * plan's agent: decide, leave an audit row, queue the job. Never runs an agent itself, so the
 * message or follow-up that wrote the event is not held up.
 */
class WakeAgentOnLedgerEventListener
{
    public const string WAKE_DISPATCHED = EventSubscription::RESERVED_PREFIX . 'wake_dispatched';
    public const int DEFAULT_DEBOUNCE_SECONDS = 30;

    /** How long past the job's start a wake still counts as pending, should the job never run. */
    private const int PENDING_GRACE_SECONDS = 600;

    public function handle(LedgerEventAppended $appended): void
    {
        $event = $appended->event;

        if (Str::startsWith($event->event_type, EventSubscription::RESERVED_PREFIX)) {
            return;
        }

        $subscriptions = EventSubscriptionRegistry::listeningTo($event);

        // One level only: what a woken agent writes wakes nobody, or two agents subscribed to each
        // other's events would keep each other awake.
        if ($subscriptions === [] || LedgerWakeScope::isActive()) {
            return;
        }

        $app = $event->app;

        if (! $app instanceof Apps) {
            return;
        }

        $debounce = $this->debounceSeconds($app);

        foreach ($subscriptions as $subscription) {
            if ($this->wroteIt($subscription['agent_id'], $event)) {
                continue;
            }

            $agent = Agent::query()->notDeleted()->find($subscription['agent_id']);

            if (! $agent instanceof Agent || ! $agent->is_active) {
                continue;
            }

            // A burst about one record (a message in, the answer out, a follow-up queued) is one
            // wake per agent: the job reads the record as it stands when it runs.
            $pendingKey = WakeAgentForLedgerEventJob::pendingKey($agent->getId(), $event);

            if (! Cache::add($pendingKey, $event->id, $debounce + self::PENDING_GRACE_SECONDS)) {
                continue;
            }

            try {
                $this->audit(
                    $event,
                    $app,
                    $subscription,
                    $debounce
                );

                // After the commit: the job reads the event row, which a worker cannot see before.
                WakeAgentForLedgerEventJob::dispatch(
                    $app,
                    $agent,
                    (int) $event->id,
                    $subscription['id']
                )
                    ->delay(now()->addSeconds($debounce))
                    ->afterCommit();
            } catch (Throwable $e) {
                report($e);

                // No job was queued to clear the mark, and it would silence this agent on the record
                // until it expired. Another event's mark is left alone.
                if ((int) Cache::get($pendingKey) === (int) $event->id) {
                    Cache::forget($pendingKey);
                }
            }
        }
    }

    private function wroteIt(int $agentId, Event $event): bool
    {
        return ($event->actor_type === 'Agent' && (int) $event->actor_id === $agentId)
            || (int) ($event->payload['by_agent_id'] ?? 0) === $agentId;
    }

    private function debounceSeconds(Apps $app): int
    {
        $configured = $app->get(LedgerConfigurationEnum::AGENT_WAKE_DEBOUNCE_SECONDS->value);

        return is_numeric($configured) ? max(0, (int) $configured) : self::DEFAULT_DEBOUNCE_SECONDS;
    }

    /**
     * @param array{id: int, agent_id: int, instruction: string|null} $subscription
     */
    private function audit(
        Event $event,
        Apps $app,
        array $subscription,
        int $debounce
    ): void {
        new AppendEventAction(
            new EventData(
                app: $app,
                company: $event->company,
                sourceDomain: 'NervousSystem',
                eventType: self::WAKE_DISPATCHED,
                sourceEntityType: $event->source_entity_type,
                sourceEntityId: $event->source_entity_id,
                actorType: 'System',
                payload: [
                    'agent_id' => $subscription['agent_id'],
                    'subscription_id' => $subscription['id'],
                    'event_id' => $event->id,
                    'event_type' => $event->event_type,
                    'delay_seconds' => $debounce,
                    'source' => 'listener',
                ],
                correlationId: $event->correlation_id,
                causationId: $event->uuid,
            ),
        )->execute();
    }
}
