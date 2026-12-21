<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kanvas\Communication\Contracts\CommunicationCarrier;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\DeliveryEvent;
use Kanvas\Communication\Support\ProviderRegistry;

/**
 * Records what a provider reported about a delivery. Providers repeat and reorder their callbacks,
 * so the same event is stored once and the delivery's status only ever moves forward. A status that
 * did move is written on the message and pushed to its channels.
 */
final class RecordDeliveryEventAction
{
    /**
     * @param string $providerStatus the provider's own word for it, kept beside our status
     * @param string|null $eventId the provider's id for this event, when it gives one: two opens in the
     *                             same second are two events, a retry of one is the same
     */
    public function __construct(
        private readonly Delivery $delivery,
        private readonly DeliveryStatusEnum $status,
        private readonly string $providerStatus,
        private readonly array $payload = [],
        private readonly ?CarbonInterface $occurredAt = null,
        private readonly ?string $errorCode = null,
        private readonly ?string $error = null,
        private readonly ?string $eventId = null
    ) {
    }

    /**
     * @return bool false when this exact event was already recorded, or is about an attempt the
     *              delivery has since been retried past
     */
    public function execute(): bool
    {
        $statusBefore = $this->delivery->status;

        try {
            $recorded = DB::connection('workflow')->transaction(fn (): bool => $this->record());
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        // After the commit, so a client told about the new status reads it back.
        if ($recorded && $this->delivery->status !== $statusBefore) {
            new RecordDeliveryOnMessageAction($this->delivery)->execute();
        }

        return $recorded;
    }

    private function record(): bool
    {
        $delivery = Delivery::query()->lockForUpdate()->findOrFail($this->delivery->getKey());

        // The caller found the delivery by an attempt's id. A retry that got in before this lock
        // gave the row a new one, and what is being reported is the attempt before it.
        if ($delivery->external_id !== $this->delivery->external_id) {
            return false;
        }

        // Stored before the event id was part of the key: a provider retrying it must still find it,
        // or an old unsubscribe would be applied again to a person who has since opted back in.
        if ($this->eventId !== null
            && DeliveryEvent::query()->where('event_key', $this->eventKey($delivery, withEventId: false))->exists()) {
            return false;
        }

        $event = DeliveryEvent::firstOrCreate(
            ['event_key' => $this->eventKey($delivery)],
            [
                'apps_id' => $delivery->apps_id,
                'companies_id' => $delivery->companies_id,
                'delivery_id' => $delivery->getId(),
                'provider_status' => $this->providerStatus,
                'error_code' => $this->errorCode,
                'error' => $this->error,
                'payload' => $this->payload,
                'occurred_at' => $this->occurredAt,
            ]
        );

        if (! $event->wasRecentlyCreated) {
            return false;
        }

        $changes = ['last_event_at' => now()];
        $outcome = $this->outcome($delivery);

        if ($outcome !== null) {
            $changes += $delivery->outcomeChanges($outcome, $this->occurredAt ?? now());
        }

        if ($delivery->status->canAdvanceTo($this->status)) {
            $changes += [
                'status' => $this->status,
                // A delivery whose outcome was lost and then reported keeps no trace of the loss.
                'error_code' => $this->status === DeliveryStatusEnum::FAILED ? $this->errorCode : null,
                'error' => $this->status === DeliveryStatusEnum::FAILED ? $this->error : null,
            ];
        }

        if ($delivery->events_closed_at === null && $this->isTerminal($delivery)) {
            $changes['events_closed_at'] = now();
        }

        $delivery->forceFill($changes)->saveOrFail();
        $this->delivery->refresh();

        return true;
    }

    /**
     * Terminal is the provider's call, not ours: after `delivered` Twilio says nothing more, while
     * WhatsApp can still report `read`. A provider that is no longer registered names no terminal
     * events, so this never closes its deliveries.
     */
    private function isTerminal(Delivery $delivery): bool
    {
        $carrier = $this->carrier($delivery);

        return $carrier !== null && in_array($this->providerStatus, $carrier::eventRetention()->terminalEvents, true);
    }

    /**
     * The provider's word says more than our status: Mailgun's open and click are both `read`.
     */
    private function outcome(Delivery $delivery): ?DeliveryOutcomeEnum
    {
        $carrier = $this->carrier($delivery);

        return $carrier !== null
            ? $carrier::outcomeOf($this->providerStatus)
            : DeliveryOutcomeEnum::fromStatus($this->status);
    }

    /**
     * @return class-string<CommunicationCarrier>|null
     */
    private function carrier(Delivery $delivery): ?string
    {
        return $delivery->provider !== null ? new ProviderRegistry()->all()[$delivery->provider] ?? null : null;
    }

    /**
     * The provider's id is part of the key because a retried delivery is the same row with a new
     * one: without it the second attempt's `failed` reads as the first one's, repeated, and the
     * delivery stays accepted. Twilio and WaSender send no event time to tell them apart.
     */
    private function eventKey(Delivery $delivery, bool $withEventId = true): string
    {
        return hash('sha256', implode('|', array_filter([
            $delivery->getKey(),
            $delivery->external_id ?? '',
            $this->providerStatus,
            $this->occurredAt?->getTimestamp() ?? '',
            $withEventId ? $this->eventId : null,
        ], static fn (mixed $part): bool => $part !== null)));
    }
}
