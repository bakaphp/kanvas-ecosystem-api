<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\Actions\EvaluateLedgerEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Ledger\Enums\LedgerQueueEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Ledger\Models\EventSubscription;
use Kanvas\NervousSystem\Ledger\Support\LedgerWakeScope;
use Throwable;

/**
 * One agent woken by one ledger event. The subscription and the agent are read again here: either
 * can be switched off while the wake waits in the queue.
 *
 * A classifier agent is handed the record the event is about and its answer is written on the
 * ledger (`ledger.agent.evaluated`); nothing here acts on that answer, a listener of that event
 * may. An agent of another type is only recorded as woken. Whatever runs here must stay inside
 * `LedgerWakeScope::during()`.
 */
class WakeAgentForLedgerEventJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public const string WOKEN = EventSubscription::RESERVED_PREFIX . 'woken';
    public const string WAKE_SKIPPED = EventSubscription::RESERVED_PREFIX . 'wake_skipped';
    public const string EVALUATED = EventSubscription::RESERVED_PREFIX . 'evaluated';
    public const string EVALUATION_FAILED = EventSubscription::RESERVED_PREFIX . 'evaluation_failed';

    public bool $deleteWhenMissingModels = true;

    /** A second run could repeat whatever the agent did on the first. */
    public int $tries = 1;

    /** One model call; past this the worker would be killed with nothing written about the wake. */
    public int $timeout = 120;

    public function __construct(
        public readonly Apps $app,
        public readonly Agent $agent,
        public readonly int $eventId,
        public readonly int $subscriptionId,
    ) {
        $this->onQueue(LedgerQueueEnum::AGENT_WAKES->value);
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $event = Event::query()->fromApp($this->app)->find($this->eventId);

        if (! $event instanceof Event) {
            return;
        }

        // Released before anything is read: an event that lands from here on queues a new wake
        // instead of being folded into this one, which may already have read past it.
        Cache::forget(self::pendingKey($this->agent->getId(), $event));

        $subscription = EventSubscription::query()
            ->fromApp($this->app)
            ->where('companies_id', $event->companies_id)
            ->where('is_active', 1)
            ->notDeleted()
            ->find($this->subscriptionId);

        $skipped = match (true) {
            $subscription === null => 'subscription_off',
            $this->agent->is_deleted || ! $this->agent->is_active => 'agent_off',
            default => null,
        };

        if ($skipped !== null) {
            $this->record($event, self::WAKE_SKIPPED, ['reason' => $skipped]);

            return;
        }

        LedgerWakeScope::during(
            $this->agent->getId(),
            fn () => $this->evaluate($event, $subscription->instruction)
        );
    }

    /**
     * The agent's answer is only written on the ledger: what a domain does with it is its listener's.
     */
    private function evaluate(Event $event, ?string $instruction): void
    {
        $startedAt = microtime(true);
        $readAt = now();

        try {
            $answer = new EvaluateLedgerEventAction($this->agent, $event, $instruction)->execute();
        } catch (Throwable $e) {
            report($e);
            $this->record(
                $event,
                self::EVALUATION_FAILED,
                ['error' => mb_substr($e->getMessage(), 0, 500)],
                EventStatusEnum::ERROR
            );

            return;
        }

        if ($answer === null) {
            $this->record($event, self::WOKEN, ['instruction' => $instruction]);

            return;
        }

        $decisionKey = self::decisionKey($answer);

        $this->record($event, self::EVALUATED, [
            'answer' => $answer,
            'read_at' => $readAt->toIso8601String(),
            'decision_key' => $decisionKey,
            'repeat' => $this->alreadyDecided($event, $decisionKey),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }

    /**
     * When the agent read the record its answer is about. Evaluations overlap and finish in any
     * order, so this, never when one finished, says which answer is newer and what it could have seen.
     */
    public static function readAt(Event $evaluation): Carbon
    {
        return Carbon::parse($evaluation->payload['read_at'] ?? $evaluation->occurred_at);
    }

    /**
     * The answer without its wording: two evaluations that reach the same decision about the same
     * evidence share a key, however the model phrased its reason.
     *
     * @param array<string, mixed> $answer
     */
    public static function decisionKey(array $answer): string
    {
        unset($answer['reason']);
        ksort($answer);

        return sha1((string) json_encode($answer));
    }

    private function alreadyDecided(Event $event, string $decisionKey): bool
    {
        return Event::query()
            ->fromApp($this->app)
            ->where('companies_id', $event->companies_id)
            ->where('source_entity_type', $event->source_entity_type)
            ->where('source_entity_id', $event->source_entity_id)
            ->where('event_type', self::EVALUATED)
            ->where('actor_type', 'Agent')
            ->where('actor_id', $this->agent->getId())
            ->where('payload->decision_key', $decisionKey)
            ->exists();
    }

    /**
     * The record the event is about, else the event itself when it concerns none.
     */
    public static function pendingKey(int $agentId, Event $event): string
    {
        $subject = $event->source_entity_id !== null
            ? $event->source_entity_type . ':' . $event->source_entity_id
            : 'event:' . $event->id;

        return 'ledger-agent-wake:' . $agentId . ':' . sha1($subject);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function record(
        Event $event,
        string $eventType,
        array $payload,
        EventStatusEnum $status = EventStatusEnum::INFO,
    ): void {
        new AppendEventAction(
            new EventData(
                app: $this->app,
                company: $event->company,
                sourceDomain: 'NervousSystem',
                eventType: $eventType,
                status: $status,
                sourceEntityType: $event->source_entity_type,
                sourceEntityId: $event->source_entity_id,
                actorType: 'Agent',
                actorId: $this->agent->getId(),
                payload: [
                    'agent_id' => $this->agent->getId(),
                    'subscription_id' => $this->subscriptionId,
                    'event_id' => $event->id,
                    'event_type' => $event->event_type,
                    ...$payload,
                ],
                correlationId: $event->correlation_id,
                causationId: $event->uuid,
            ),
        )->execute();
    }
}
