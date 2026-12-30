<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Actions;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Knowledge\Events\KnowledgeIndexRequested;
use Kanvas\Intelligence\Knowledge\Sources\LedgerKnowledgeSource;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\LedgerConfigurationEnum;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventAppended;
use Kanvas\NervousSystem\Ledger\Events\LedgerEventBroadcast;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Throwable;

class AppendEventAction
{
    public function __construct(
        protected readonly EventData $data,
    ) {
    }

    public function execute(): Event
    {
        $event = new Event();
        $event->apps_id = $this->data->app->getId();
        $event->companies_id = $this->data->company?->getId() ?? 0;
        $event->source_domain = $this->data->sourceDomain;
        $event->source_entity_type = $this->data->sourceEntityType;
        $event->source_entity_id = $this->data->sourceEntityId;
        $event->event_type = $this->data->eventType;
        $event->actor_type = $this->data->actorType;
        $event->actor_id = $this->data->actorId;
        $event->status = $this->data->status->value;
        $event->payload = $this->data->payload;
        $event->payload_schema_version = $this->data->payloadSchemaVersion;
        $event->result = $this->data->result;
        $event->error = $this->data->error;
        $event->duration_ms = $this->data->durationMs;
        $event->correlation_id = $this->data->correlationId;
        $event->causation_id = $this->data->causationId;
        $event->occurred_at = $this->data->occurredAt ?? Carbon::now();
        $event->saveOrFail();

        $this->announce($event);
        $this->maybeBroadcast($event);
        $this->maybeIndexMemory($event);

        return $event;
    }

    /**
     * Tells the backend the row exists, whatever the app's broadcast settings say. Reported and
     * swallowed like the broadcast: a listener that fails must not undo or block the ledger write.
     */
    protected function announce(Event $event): void
    {
        try {
            if ($this->data->app instanceof Apps) {
                $event->setRelation('app', $this->data->app);
            }

            LedgerEventAppended::dispatch($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A saved memory or an allowlisted outcome becomes a company-memory document, queued so the embed
     * never sits on the ledger write. Swallowed like the broadcast: the row is already persisted.
     */
    protected function maybeIndexMemory(Event $event): void
    {
        if ($event->companies_id < 1 || ! LedgerKnowledgeSource::wants($event->event_type)) {
            return;
        }

        try {
            if ($this->data->app instanceof Apps) {
                $event->setRelation('app', $this->data->app);
            }

            KnowledgeIndexRequested::dispatchIfEnabled($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Broadcast the event over Pusher. Default is ON — Kanvas IS the
     * nervous system, so live ledger broadcasting is core, not opt-in.
     * Apps that need to suppress it (heavy synthetic load, debug runs)
     * set `broadcast_ledger_events = false` explicitly.
     *
     * Optional allowlist via `broadcast_ledger_event_types` restricts to
     * specific event-type prefixes when set. Empty/unset = broadcast all.
     *
     * Failures are swallowed: a broadcasting outage must not break ledger
     * writes. The event row is already persisted at this point.
     */
    protected function maybeBroadcast(Event $event): void
    {
        try {
            $app = $this->data->app;

            // Only a stored value that parses as false suppresses; unset means broadcast.
            if (! $app->getBool(LedgerConfigurationEnum::BROADCAST_LEDGER_EVENTS->value, default: true)) {
                return;
            }

            // No allowlist (or only blank entries) → broadcast everything; otherwise only matching prefixes.
            $prefixes = array_values(array_filter(
                (array) $app->get(LedgerConfigurationEnum::BROADCAST_LEDGER_EVENT_TYPES->value, []),
                static fn (mixed $prefix): bool => is_string($prefix) && $prefix !== '',
            ));

            if ($prefixes !== [] && ! Str::startsWith($event->event_type, $prefixes)) {
                return;
            }

            LedgerEventBroadcast::dispatch($event);
        } catch (Throwable) {
            // intentional: never let a broadcast failure roll back a ledger write
        }
    }
}
