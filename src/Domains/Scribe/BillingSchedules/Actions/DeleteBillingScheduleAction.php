<?php

declare(strict_types=1);

namespace Kanvas\Scribe\BillingSchedules\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\BillingSchedules\Models\BillingSchedule;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;

/**
 * Soft-deletes the schedule and its run rows. Invoices it already created are untouched: they are
 * on the books (or waiting for approval) on their own.
 *
 * A SOW's payment schedule is never deleted: it is what stops its quote being converted whole, so without it the
 * quote could be invoiced in full on top of the payments already billed. It is paused instead.
 */
class DeleteBillingScheduleAction
{
    use LocksDocumentRow;

    public function __construct(
        public readonly BillingSchedule $schedule,
    ) {
    }

    public function execute(): bool
    {
        $this->withRowLocked($this->schedule, function (): void {
            if ($this->schedule->source_quote_id !== null) {
                throw new ValidationException(
                    "Billing schedule {$this->schedule->getId()} bills the payments of signed quote "
                    . "{$this->schedule->source_quote_id}, so it is not deleted. Pause it to stop billing."
                );
            }

            $this->schedule->delete();
        });

        $this->schedule->emitLedgerEvent(eventType: 'scribe.billing_schedule.deleted');

        return true;
    }
}
