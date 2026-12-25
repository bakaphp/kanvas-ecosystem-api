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
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Workflow\Enums\IntegrationsEnum;

class RecordTookanTaskStatusAction
{
    public const string SERVICE = 'delivery';

    public function __construct(
        protected Order $order,
        protected int $jobStatus,
        protected array $payload = [],
    ) {
    }

    public function execute(): OrderShippingDetail
    {
        $detail = new ResolveOrderShippingDetailAction(
            $this->order,
            IntegrationsEnum::TOOKAN->value,
            self::SERVICE
        )->execute();
        $status = TookanJobStatusEnum::tryFrom($this->jobStatus);

        $this->recordTask($detail);

        if ($this->isRepeatedStatus($detail)) {
            return $detail->refresh();
        }

        new RecordShippingEventAction(
            detail: $detail,
            status: $status?->shippingStatus(),
            rawCode: (string) $this->jobStatus,
            description: $status?->name,
            location: Str::trimToNull($this->payload['job_address'] ?? null),
            occurredAt: Carbon::now(),
        )->execute();

        return $detail->refresh();
    }

    private function isRepeatedStatus(OrderShippingDetail $detail): bool
    {
        return $detail->events()->latest('id')->value('raw_code') === (string) $this->jobStatus;
    }

    private function recordTask(OrderShippingDetail $detail): void
    {
        $taskId = Str::trimToNull((string) ($this->payload['job_id'] ?? $this->order->get('tookan_task_id')));

        if ($taskId === null || $detail->tracking_number === $taskId) {
            return;
        }

        new RecordShippingBookingAction(
            detail: $detail,
            trackingNumber: $taskId,
            trackingUrl: Str::trimToNull($this->payload['tracking_link'] ?? $this->order->get('tookan_tracking_link')),
        )->execute();
    }
}
