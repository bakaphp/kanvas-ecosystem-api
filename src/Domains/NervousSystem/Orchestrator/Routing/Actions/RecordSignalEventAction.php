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
use Throwable;

final readonly class RecordSignalEventAction
{
    private const array REASONS = [
        'empty_content', 'source_filtered', 'duplicate', 'input_limit', 'output_limit', 'segment_limit',
        'invalid_segments', 'segmentation_failed', 'no_candidates', 'unmatched', 'ambiguous_records',
        'confirmation_required', 'low_confidence', 'classification_failed', 'ingest_failed', 'no_agent',
        'delivery_failed', 'inbox_unavailable', 'retry_exhausted', 'human_confirmed', 'human_dismissed', 'unassigned',
    ];

    public function __construct(private ReceiverWebhook $receiver)
    {
    }

    public static function reason(string $code): string
    {
        return in_array($code, self::REASONS, true) ? $code : 'unassigned';
    }

    public function execute(
        string $event,
        ?InboundSignal $signal = null,
        ?string $reason = null,
        ?SignalReview $review = null,
        ?RoutingCandidate $destination = null,
        ?float $confidence = null,
        bool $duplicate = false,
        ?SignalSourceEnum $source = null,
    ): void {
        $record = $destination?->record;

        try {
            new AppendEventAction(new EventData(
                app: $this->receiver->app,
                company: $this->receiver->company,
                sourceDomain: 'Orchestrator',
                eventType: 'orchestrator.signal.' . $event,
                status: $event === 'escalation_failed' ? EventStatusEnum::ERROR : EventStatusEnum::INFO,
                sourceEntityType: $record !== null ? $record::class : null,
                sourceEntityId: $record?->getKey(),
                actorType: 'Agent',
                actorId: $this->receiver->configuration['orchestrator_agent_id'] ?? null,
                payload: [
                    'source' => ($signal?->source ?? $source)?->value,
                    'ingest_type' => $signal?->kind->value,
                    'external_id' => $this->safeId($signal?->externalId),
                    'parent_external_id' => $this->safeId($signal?->metadata['segment_of'] ?? $signal?->externalId),
                    'segment_index' => $signal?->metadata['segment_index'] ?? null,
                    'review_id' => $review?->getId(),
                    'approval_message_id' => $review?->approval_message_id,
                    'destination_type' => $destination?->type->value,
                    'destination_id' => $destination?->id(),
                    'confidence' => $confidence,
                    'reason' => $reason !== null ? self::reason($reason) : null,
                    'duplicate' => $duplicate,
                    'retry_attempt' => $review?->attempt_count,
                    'retry_outcome' => $review?->state,
                ],
            ))->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function safeId(?string $id): ?string
    {
        return $id !== null && ! preg_match('/^[\w:#.\-]{1,200}$/D', $id) ? hash('sha256', $id) : $id;
    }
}
