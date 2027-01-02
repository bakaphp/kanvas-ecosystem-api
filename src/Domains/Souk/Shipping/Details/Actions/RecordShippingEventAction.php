<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingEvent;

class RecordShippingEventAction
{
    public function __construct(
        protected OrderShippingDetail $detail,
        protected ?ShippingStatusEnum $status,
        protected string $rawCode,
        protected ?string $description,
        protected ?string $location,
        protected Carbon $occurredAt,
        protected bool $fromCarrier = true,
    ) {
    }

    public function execute(): ?OrderShippingEvent
    {
        return DB::connection('commerce')->transaction(function (): ?OrderShippingEvent {
            $this->detail->lockAndRefresh();

            if ($this->alreadyRecorded() || $this->repeatsTheCarrier()) {
                return null;
            }

            $movesStatus = $this->movesStatus();

            $event = $this->detail->events()->create([
                'status' => $this->status ?? $this->detail->status,
                'is_mapped' => $this->fromCarrier && $this->status !== null,
                'raw_code' => $this->rawCode,
                'description' => $this->description,
                'location' => $this->location,
                'occurred_at' => $this->occurredAt,
            ]);

            if ($movesStatus) {
                $this->moveStatus();
            }

            return $event;
        });
    }

    private function alreadyRecorded(): bool
    {
        return $this->detail->events()
            ->where('raw_code', $this->rawCode)
            ->where('occurred_at', $this->occurredAt)
            ->exists();
    }

    private function repeatsTheCarrier(): bool
    {
        return ! $this->fromCarrier && $this->detail->status === $this->status;
    }

    private function movesStatus(): bool
    {
        if (! $this->fromCarrier) {
            return true;
        }

        if ($this->status === null || ($this->detail->status->isFinal() && ! $this->status->isFinal())) {
            return false;
        }

        return ! $this->isOlderThanTimeline();
    }

    private function isOlderThanTimeline(): bool
    {
        $latest = $this->detail->events()->reorder()->where('is_mapped', 1)->max('occurred_at');

        return $latest !== null && $this->occurredAt->lessThan(Carbon::parse($latest));
    }

    private function moveStatus(): void
    {
        $this->detail->status = $this->status;

        if ($this->status === ShippingStatusEnum::DELIVERED) {
            $this->detail->delivered_at = $this->occurredAt;
        }

        $this->detail->save();
    }
}
