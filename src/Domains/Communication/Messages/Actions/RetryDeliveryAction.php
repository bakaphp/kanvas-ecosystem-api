<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Jobs\DispatchDeliveryJob;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\Models\DailyStat;

final class RetryDeliveryAction
{
    public function __construct(private readonly Delivery $delivery)
    {
    }

    /**
     * @return bool whether the delivery was queued again. Only a failed delivery is: accepted would
     *              be a second message, and unknown may already have been one. Never a send to an
     *              address: it goes to the number saved then, which may no longer be that person's.
     */
    public function execute(): bool
    {
        if ($this->delivery->status !== DeliveryStatusEnum::FAILED || $this->delivery->to_address === null) {
            return false;
        }

        if ($this->delivery->request?->isToAddress()) {
            return false;
        }

        $connection = $this->delivery->connection;

        if ($connection === null) {
            return false;
        }

        $unavailable = $connection->unavailableReason();

        if ($unavailable !== null) {
            $this->delivery->forceFill(['error_code' => $unavailable])->saveOrFail();

            return false;
        }

        // A retry is a decision made now, so it carries the connection's version as it is now.
        $changes = [
            'status' => DeliveryStatusEnum::PENDING->value,
            // The id of the attempt that failed: a lost outcome of this one must not be
            // settled from it.
            'external_id' => null,
            'error_code' => null,
            'error' => null,
            'events_closed_at' => null,
            'activation_version' => $connection->activation_version,
            'last_event_at' => now(),
        ];

        $requeued = DB::connection('workflow')->transaction(function () use ($changes): bool {
            $updated = Delivery::query()
                ->whereKey($this->delivery->getKey())
                ->where('status', DeliveryStatusEnum::FAILED->value)
                ->update($changes) === 1;

            // The conditional update bypasses the model, so the daily totals are moved here.
            if ($updated) {
                DailyStat::recordUpdate($this->delivery, $changes);
            }

            return $updated;
        });

        if (! $requeued) {
            return false;
        }

        DispatchDeliveryJob::dispatch($this->delivery->refresh());

        return true;
    }
}
