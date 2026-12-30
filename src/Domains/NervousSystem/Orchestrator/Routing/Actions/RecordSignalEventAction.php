<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\Workflow\Models\ReceiverWebhook;

final class RecordSignalEventAction
{
    public function __construct(private ReceiverWebhook $receiver)
    {
    }

    public function execute(
        string $event,
        InboundSignal|SignalSourceEnum $signal,
        ?string $reason = null,
        ?SignalReview $review = null,
        ?RoutingCandidate $target = null,
        ?float $confidence = null,
        bool $duplicate = false,
        ?int $messageId = null,
    ): void {
        $source = $signal instanceof InboundSignal ? $signal->source : $signal;
        $signal = $signal instanceof InboundSignal ? $signal : null;
        $entity = $target?->record;
        new AppendEventAction(
            new EventData(
                app: $this->receiver->app,
                company: $this->receiver->company,
                sourceDomain: 'Orchestrator',
                eventType: 'orchestrator.signal.' . $event,
                status: EventStatusEnum::INFO,
                sourceEntityType: $entity !== null ? $entity::class : null,
                sourceEntityId: $entity?->getKey(),
                actorType: 'System',
                payload: [
                    'source' => $source->value,
                    'kind' => $signal?->kind->value,
                    'external_id' => $signal?->externalId,
                    'parent_external_id' => $signal?->metadata['segment_of'] ?? $review?->external_id,
                    'segment_index' => $signal?->metadata['segment_index'] ?? null,
                    'review_id' => $review?->getId(),
                    'approval_message_id' => $review?->approval_message_id,
                    'attempt' => $review?->attempts,
                    'destination_type' => $target?->type->value,
                    'destination_id' => $target?->id(),
                    'message_id' => $messageId,
                    'confidence' => $confidence,
                    'duplicate' => $duplicate,
                    'reason' => match ($reason) {
                        'empty_or_filtered', 'input_overflow', 'segment_overflow', 'invalid_segments', 'output_limit',
                        'no_candidates', 'no_selection', 'ambiguous_record', 'classification_error', 'approval',
                        'triage', 'no_agent', 'delivery_failed', 'ingest_failed', 'inbox_unavailable' => $reason,
                        default => null,
                    },
                ],
            ),
        )->execute();
    }
}
