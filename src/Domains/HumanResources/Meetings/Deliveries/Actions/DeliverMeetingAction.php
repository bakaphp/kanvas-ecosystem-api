<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Deliveries\DataTransferObject\MeetingDelivery as MeetingDeliveryData;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryTargetEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Jobs\DeliverMeetingJob;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryDocument;
use Throwable;

class DeliverMeetingAction
{
    /**
     * Longer than the job's timeout plus the queue's redelivery (`retry_after` 4000).
     */
    public const int PENDING_GIVEN_UP_SECONDS = 7200;

    public function __construct(
        protected readonly MeetingDeliveryData $data,
    ) {
    }

    /**
     * A meeting goes to a target once. Asking again answers with the delivery there already is,
     * marked as a repeat, and nothing is written and nobody is woken; only a delivery that failed,
     * which reached nobody, is tried again.
     */
    public function execute(): MeetingDelivery
    {
        // Refuses a meeting with no finished notes.
        $document = new MeetingDeliveryDocument($this->data->meeting);

        if ($this->data->target === MeetingDeliveryTargetEnum::ORCHESTRATOR
            && ! ($this->data->includeTranscript && $document->hasTranscript())) {
            throw new ValidationException('The orchestrator routes a meeting by its transcript: it cannot be left out');
        }

        $delivery = $this->claim();

        if ($delivery === null) {
            $existing = $this->existing() ?? throw new ValidationException('The delivery could not be recorded');
            $existing->isRepeat = true;

            return $existing;
        }

        if (! $this->data->target->isQueued()) {
            return new PerformMeetingDeliveryAction($delivery)->execute();
        }

        try {
            DeliverMeetingJob::dispatch($delivery);
        } catch (Throwable $e) {
            // Never queued: left pending it would answer every later request as a duplicate.
            $delivery->failIfPending('The delivery could not be queued.');

            throw $e;
        }

        // Already run on a sync queue.
        return $delivery->refresh();
    }

    /**
     * Null when this request is not the one that delivers. The unique key decides between two
     * requests for a new delivery, and the conditional update between two retries of a failed one.
     */
    protected function claim(): ?MeetingDelivery
    {
        $existing = $this->existing();

        if ($existing === null) {
            try {
                return MeetingDelivery::query()->create($this->key() + $this->attempt());
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        }

        $retried = MeetingDelivery::query()
            ->whereKey($existing->getKey())
            ->where(fn (Builder $ended) => $ended
                ->where('status', MeetingDeliveryStatusEnum::FAILED->value)
                // A request or a worker that died without a word: past any run still alive, it is tried again.
                ->orWhere(fn (Builder $stale) => $stale
                    ->where('status', MeetingDeliveryStatusEnum::PENDING->value)
                    ->where('updated_at', '<', now()->subSeconds(self::PENDING_GIVEN_UP_SECONDS))))
            ->update($this->attempt() + ['reason' => null, 'updated_at' => now()]);

        return $retried === 1 ? $existing->refresh() : null;
    }

    protected function existing(): ?MeetingDelivery
    {
        return MeetingDelivery::query()->where($this->key())->first();
    }

    /**
     * @return array<string, int|string>
     */
    protected function key(): array
    {
        return [
            'meetings_id' => $this->data->meeting->getId(),
            'target' => $this->data->target->value,
            'target_id' => $this->data->targetId(),
        ];
    }

    /**
     * @return array<string, bool|string>
     */
    protected function attempt(): array
    {
        return [
            'status' => MeetingDeliveryStatusEnum::PENDING->value,
            'include_transcript' => $this->data->includeTranscript,
            'is_automatic' => $this->data->isAutomatic,
        ];
    }
}
