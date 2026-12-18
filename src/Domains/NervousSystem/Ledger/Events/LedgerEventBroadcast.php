<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Events;

use Baka\Traits\LimitsBroadcastPayload;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Kanvas\NervousSystem\Ledger\Enums\LedgerQueueEnum;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Ledger\Services\LedgerEventDispatcher;
use Override;

class LedgerEventBroadcast implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use LimitsBroadcastPayload;
    use SerializesModels;

    /**
     * Fire on the dedicated ledger worker — keeps Pusher latency off
     * the request thread and isolates broadcast failures from the
     * ledger write that triggered them.
     */
    public string $broadcastQueue = LedgerQueueEnum::LEDGER->value;

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(
        public Event $event,
    ) {
    }

    /**
     * Channels (frontend pairs must match exactly):
     *   - company-{cid}-app-{aid}-ledger
     *   - app-{aid}-ledger
     *   - company-{cid}-app-{aid}-agent-{actor_id}-ledger  (only when actor_type='Agent')
     *
     * @return array<int, Channel>
     */
    #[Override]
    public function broadcastOn(): array
    {
        $channels = [
            new Channel(
                'company-' . $this->event->companies_id
                . '-app-' . $this->event->apps_id
                . '-ledger'
            ),
            new Channel('app-' . $this->event->apps_id . '-ledger'),
        ];

        if ($this->event->actor_type === 'Agent' && $this->event->actor_id !== null) {
            $channels[] = new Channel(
                'company-' . $this->event->companies_id
                . '-app-' . $this->event->apps_id
                . '-agent-' . $this->event->actor_id
                . '-ledger'
            );
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'ledger.event.appended';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->event->id,
            'uuid' => $this->event->uuid,
            'apps_id' => $this->event->apps_id,
            'companies_id' => $this->event->companies_id,
            'source_domain' => $this->event->source_domain,
            'source_entity_type' => $this->event->source_entity_type,
            'source_entity_id' => $this->event->source_entity_id,
            'event_type' => $this->event->event_type,
            'category' => Event::categoryFor($this->event->event_type, $this->event->status)?->value,
            'actor_type' => $this->event->actor_type,
            'actor_id' => $this->event->actor_id,
            'status' => $this->event->status,
            'payload' => $this->limitBroadcastPayload($this->publicPayload()),
            'duration_ms' => $this->event->duration_ms,
            'correlation_id' => $this->event->correlation_id,
            'causation_id' => $this->event->causation_id,
            'occurred_at' => $this->event->occurred_at->toIso8601String(),
        ];
    }

    /**
     * The ledger channels are public Pusher channels: a model whose stored payload names something a
     * subscriber must not read (a contact's email or phone) lists it in LEDGER_BROADCAST_HIDDEN_FIELDS.
     * The stored row keeps it for the audit.
     */
    private function publicPayload(): mixed
    {
        $payload = $this->event->payload;
        $type = (string) $this->event->source_entity_type;
        $constant = $type . '::LEDGER_BROADCAST_HIDDEN_FIELDS';

        if (! is_array($payload) || ! class_exists($type) || ! defined($constant)) {
            return $payload;
        }

        $hidden = constant($constant);
        $payload = LedgerEventDispatcher::redact($payload, $hidden);

        // An event a domain emits by hand carries its fields at the top, not under `attributes`.
        foreach ($hidden as $field) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = '[redacted]';
            }
        }

        return $payload;
    }
}
