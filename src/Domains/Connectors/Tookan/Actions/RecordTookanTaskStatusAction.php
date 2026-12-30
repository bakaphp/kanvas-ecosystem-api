<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Tookan\Actions;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Connectors\Tookan\Enums\TookanJobStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingBookingAction;
use Kanvas\Souk\Shipping\Details\Actions\RecordShippingEventAction;
use Kanvas\Souk\Shipping\Details\Actions\ResolveOrderShippingDetailAction;
use Kanvas\Souk\Shipping\Details\Concerns\LocksOrderShipping;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Workflow\Enums\IntegrationsEnum;

class RecordTookanTaskStatusAction
{
    use LocksOrderShipping;

    public const string SERVICE = 'delivery';
    public const string DELIVERY_JOB_TYPE = '1';

    public function __construct(
        protected Order $order,
        protected int $jobStatus,
        protected array $payload = [],
        protected ?Carbon $occurredAt = null,
    ) {
    }

    public function execute(): ?OrderShippingDetail
    {
        if (! $this->isDeliveryTask()) {
            return null;
        }

        return $this->whileOrderIsLocked($this->order, fn (): OrderShippingDetail => $this->record());
    }

    private function record(): OrderShippingDetail
    {
        $occurredAt = $this->occurredAt ?? Carbon::now();
        $detail = new ResolveOrderShippingDetailAction(
            $this->order,
            IntegrationsEnum::TOOKAN->value,
            self::SERVICE
        )->execute();
        $status = TookanJobStatusEnum::tryFrom($this->jobStatus);

        $this->recordTask($detail, $occurredAt);

        if ($this->isRepeatedStatus($detail)) {
            return $detail->refresh();
        }

        new RecordShippingEventAction(
            detail: $detail,
            status: $status?->shippingStatus(),
            rawCode: (string) $this->jobStatus,
            description: $status?->name,
            location: Str::trimToNull($this->payload['job_address'] ?? null),
            occurredAt: $occurredAt,
        )->execute();

        return $detail->refresh();
    }

    private function isDeliveryTask(): bool
    {
        $jobType = $this->payload['job_type'] ?? null;

        return $jobType === null || (string) $jobType === self::DELIVERY_JOB_TYPE;
    }

    private function isRepeatedStatus(OrderShippingDetail $detail): bool
    {
        return $detail->events()->reorder()->latest('id')->value('raw_code') === (string) $this->jobStatus;
    }

    private function recordTask(OrderShippingDetail $detail, Carbon $occurredAt): void
    {
        $taskId = Str::trimToNull((string) ($this->payload['job_id'] ?? $this->order->get('tookan_task_id')));
        $trackingUrl = Str::trimToNull($this->payload['tracking_link'] ?? $this->order->get('tookan_tracking_link'));

        if ($taskId === null) {
            return;
        }

        if ($detail->tracking_number === $taskId && ($trackingUrl === null || $detail->tracking_url === $trackingUrl)) {
            return;
        }

        new RecordShippingBookingAction(
            detail: $detail,
            trackingNumber: $taskId,
            trackingUrl: $trackingUrl,
            bookedAt: $occurredAt,
        )->execute();
    }
}
